<?php
declare(strict_types=1);

namespace BedrockVoiceChat;

use Closure;
use pocketmine\scheduler\AsyncTask;

final class SyncTask extends AsyncTask{
    public function __construct(private string $url, private string $secret, private string $payload, Closure $done){
        $this->storeLocal('done', $done);
    }

    public function onRun() : void{
        $reply = '';
        $handle = curl_init($this->url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $this->payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $this->secret],
            CURLOPT_CONNECTTIMEOUT_MS => 1200, CURLOPT_TIMEOUT_MS => 2500, CURLOPT_NOSIGNAL => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_WRITEFUNCTION => static function($curl, string $chunk) use (&$reply) : int{
                if(strlen($reply) + strlen($chunk) > 32768){
                    return 0;
                }
                $reply .= $chunk;
                return strlen($chunk);
            }
        ]);
        $ok = curl_exec($handle) !== false;
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $body = $ok && $status === 200 ? json_decode($reply, true) : null;
        $this->setResult(is_array($body) && is_array($body['connected'] ?? null) && is_array($body['speaking'] ?? null)
            ? $body : ['error' => $status]);
    }

    public function onCompletion() : void{
        ($this->fetchLocal('done'))($this->getResult());
    }
}
