<?php
declare(strict_types=1);

namespace BedrockVoiceChat;

use DomainException;

final class Groups{
    private array $memberships = [];
    private array $invitations = [];
    private array $rooms = [];
    private string $pepper;

    public function __construct(){
        $this->pepper = random_bytes(32);
    }

    public function of(string $player) : ?string{
        return $this->memberships[$player] ?? null;
    }

    public function create(string $player, string $name, string $password = '') : void{
        if($this->of($player) !== null){
            throw new DomainException('Verlasse zuerst deine aktuelle Gruppe.');
        }
        $name = trim($name);
        if(!preg_match('/^[\p{L}\p{N} _.-]{1,28}$/uD', $name) || strlen($password) > 64){
            throw new DomainException('Gruppenname: 1–28 Buchstaben, Ziffern, Leerzeichen oder ._-. Passwort: maximal 64 Bytes.');
        }
        if($this->find($name) !== null){
            throw new DomainException('Dieser Gruppenname ist bereits vergeben.');
        }
        $id = bin2hex(random_bytes(16));
        $this->rooms[$id] = ['name' => $name, 'password' => $password === '' ? null : hash_hmac('sha256', $password, $this->pepper)];
        $this->memberships[$player] = $id;
        unset($this->invitations[$player]);
    }

    private function find(string $name) : ?string{
        foreach($this->rooms as $id => $room){
            if(strcasecmp($room['name'], $name) === 0){
                return $id;
            }
        }
        return null;
    }

    public function name(string $group) : string{
        return $this->rooms[$group]['name'];
    }

    public function join(string $player, string $name, string $password) : void{
        $group = $this->find(trim($name));
        $hash = $this->rooms[$group]['password'] ?? null;
        if($this->of($player) !== null || $hash === null || strlen($password) > 64 || !hash_equals($hash, hash_hmac('sha256', $password, $this->pepper))){
            throw new DomainException('Beitritt fehlgeschlagen. Prüfe Gruppenname und Passwort.');
        }
        $this->memberships[$player] = $group;
        unset($this->invitations[$player]);
    }

    public function invite(string $from, string $to, int $now) : void{
        $group = $this->of($from);
        if($group === null){
            throw new DomainException('Erstelle zuerst mit /voice create eine Gruppe.');
        }
        if($this->of($to) !== null){
            throw new DomainException('Dieser Spieler ist bereits in einer Gruppe.');
        }
        $previous = $this->invitations[$to] ?? null;
        if($previous !== null && $previous['until'] > $now && $this->of($previous['from']) === $previous['group']){
            throw new DomainException('Dieser Spieler hat bereits eine offene Einladung.');
        }
        $this->invitations[$to] = ['from' => $from, 'group' => $group, 'until' => $now + 60];
    }

    public function accept(string $player, int $now) : void{
        $invitation = $this->invitations[$player] ?? null;
        unset($this->invitations[$player]);
        if($this->of($player) !== null || $invitation === null || $invitation['until'] <= $now
            || $this->of($invitation['from']) !== $invitation['group']){
            throw new DomainException('Es liegt keine gültige Einladung vor.');
        }
        $this->memberships[$player] = $invitation['group'];
    }

    public function leave(string $player) : void{
        $group = $this->of($player);
        unset($this->memberships[$player], $this->invitations[$player]);
        if($group !== null && !in_array($group, $this->memberships, true)){
            unset($this->rooms[$group]);
        }
        foreach($this->invitations as $target => $invitation){
            if($invitation['from'] === $player){
                unset($this->invitations[$target]);
            }
        }
    }
}
