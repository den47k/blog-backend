<?php

namespace App\Services\Realtime;

use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CentrifugoClient
{
    public function __construct(
        private readonly string $url,
        private readonly ?string $apiKey,
        private readonly string $tokenHmacSecret,
        private readonly int $connectionTokenTtl,
        private readonly int $subscriptionTokenTtl,
        private readonly int $httpTimeout,
        private readonly float $httpConnectTimeout,
    ) {}

    public function broadcast(array $channels, array $data): void
    {
        if (empty($channels)) {
            return;
        }

        $this->call('broadcast', ['channels' => array_values($channels), 'data' => $data]);
    }

    public function subscribe(string $userId, string $channel): void
    {
        $this->call('subscribe', ['user' => $userId, 'channel' => $channel]);
    }

    public function unsubscribe(string $userId, string $channel): void
    {
        $this->call('unsubscribe', ['user' => $userId, 'channel' => $channel]);
    }

    public function generateConnectionToken(string $userId, array $channels = []): string
    {
        $claims = [
            'sub' => $userId,
            'exp' => time() + $this->connectionTokenTtl,
        ];

        if ($channels !== []) {
            $claims['channels'] = array_values($channels);
        }

        return JWT::encode($claims, $this->tokenHmacSecret, 'HS256');
    }

    public function generateSubscriptionToken(string $userId, string $channel): string
    {
        return JWT::encode([
            'sub' => $userId,
            'channel' => $channel,
            'exp' => time() + $this->subscriptionTokenTtl,
        ], $this->tokenHmacSecret, 'HS256');
    }

    private function call(string $method, array $params): void
    {
        try {
            $response = Http::withHeaders($this->headers())
                ->connectTimeout($this->httpConnectTimeout)
                ->timeout($this->httpTimeout)
                ->acceptJson()
                ->asJson()
                ->post(rtrim($this->url, '/').'/api/'.$method, $params);
        } catch (ConnectionException $e) {
            Log::warning('Centrifugo unreachable', [
                'method' => $method,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($response->failed()) {
            Log::warning('Centrifugo HTTP error', [
                'method' => $method,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return;
        }

        $body = $response->json();
        if (is_array($body) && isset($body['error'])) {
            Log::warning('Centrifugo API error', [
                'method' => $method,
                'error' => $body['error'],
            ]);
        }
    }

    private function headers(): array
    {
        $headers = [];
        if ($this->apiKey !== null && $this->apiKey !== '') {
            $headers['X-API-Key'] = $this->apiKey;
        }

        return $headers;
    }
}
