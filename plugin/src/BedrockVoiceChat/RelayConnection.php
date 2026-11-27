<?php
declare(strict_types=1);

namespace BedrockVoiceChat;

use RuntimeException;

final class RelayConnection{
    public readonly string $id;

    private function __construct(private string $secret){
        $this->id = hash('sha256', hex2bin($secret));
    }

    public static function load(string $folder) : self{
        $path = $folder . '/identity.key';
        if(!is_file($path)){
            $temp = tempnam($folder, '.identity-');
            if($temp === false){
                throw new RuntimeException('Identitätsdatei konnte nicht angelegt werden.');
            }
            try{
                if(!chmod($temp, 0600) || file_put_contents($temp, bin2hex(random_bytes(32))) !== 64
                    || (!@link($temp, $path) && !is_file($path))){
                    throw new RuntimeException('Die Serveridentität konnte nicht gespeichert werden.');
                }
            }finally{
                unlink($temp);
            }
        }
        $secret = trim((string) file_get_contents($path));
        if(!preg_match('/^[a-f0-9]{64}$/D', $secret)){
            throw new RuntimeException('Die gespeicherte Serveridentität ist ungültig.');
        }
        return new self($secret);
    }

    public static function endpoint(string $value) : string{
        $value = rtrim(trim($value), '/');
        if($value === ''){
            return '';
        }
        $url = parse_url($value);
        if(!is_array($url) || empty($url['host']) || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])
            || (($url['scheme'] ?? '') !== 'https' && !(($url['scheme'] ?? '') === 'http' && in_array($url['host'], ['127.0.0.1', '[::1]'], true)))){
            throw new RuntimeException('relay-url benötigt HTTPS oder HTTP am Loopback-Interface.');
        }
        return $value;
    }

    public function sync(string $endpoint, array $snapshot, \Closure $done) : SyncTask{
        return new SyncTask($endpoint . '/v1/servers/' . $this->id . '/sync', $this->secret, json_encode($snapshot, JSON_THROW_ON_ERROR), $done);
    }
}
