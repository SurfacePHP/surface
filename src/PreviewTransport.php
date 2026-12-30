<?php

declare(strict_types=1);

namespace Surface;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/** @internal Authenticated, bounded HTTP transport for preview snapshots. */
final readonly class PreviewTransport
{
    private const MAX_MESSAGE = 8 * 1024 * 1024;

    private string $endpoint;
    private ClientInterface $http;
    private ClientInterface $poll;
    private ClientInterface $bootstrap;

    public function __construct(
        string $url,
        #[\SensitiveParameter]
        private string $token,
        ?ClientInterface $http = null,
    ) {
        $this->endpoint = PreviewAddress::endpoint($url, $token);
        $this->http = $http ?? self::client(2);
        // A tick can restart PHP after an edit. PreviewConnection can recover
        // the interrupted poll if the worker takes longer than this budget.
        $this->poll = $http ?? self::client(6);
        $this->bootstrap = $http ?? self::client(12);
    }

    private static function client(int $timeout): Client
    {
        return new Client([
            'handler' => new StreamHandler(),
            'timeout' => $timeout,
            'stream' => true,
            'allow_redirects' => false,
            'http_errors' => false,
            'proxy' => '',
        ]);
    }

    /** @param array<string, array|\stdClass|string|int|float|bool|null> $payload */
    public function request(array $payload): ?\stdClass
    {
        try {
            $client = match ($payload['action'] ?? null) {
                'snapshot' => $this->bootstrap,
                'tick' => $this->poll,
                default => $this->http,
            };
            $response = $client->sendRequest(
                new Request(
                    'POST',
                    $this->endpoint,
                    [
                        'Content-Type' => 'application/json',
                        'Surface-Preview-Protocol' => (string) Protocol::PREVIEW,
                        'Surface-Preview-Features' => 'adaptive-ui, window-controls, navigation-events, accessibility',
                        'Authorization' => 'Bearer ' . $this->token,
                    ],
                    json_encode($payload, JSON_THROW_ON_ERROR),
                ),
            );
        } catch (ClientExceptionInterface $error) {
            throw new RuntimeException('Cannot reach the Surface Go preview server.', previous: $error);
        }
        $stream = $response->getBody();
        $body = '';
        try {
            self::validateResponse($response);
            $length = null;
            if ($response->hasHeader('Content-Length')) {
                $header = trim($response->getHeaderLine('Content-Length'));
                if (!ctype_digit($header)) {
                    throw new RuntimeException('Invalid preview response length.');
                }
                $length = (int) $header;
                if ($length > self::MAX_MESSAGE) {
                    throw new RuntimeException('Preview response exceeds 8 MiB. Reduce the snapshot size.');
                }
            }
            // The embedded HTTP stream may report a read error past the last byte.
            $limit = $length ?? (self::MAX_MESSAGE + 1);
            while (strlen($body) < $limit) {
                $chunk = $stream->read(min(65_536, $limit - strlen($body)));
                if ($chunk === '') {
                    if ($length !== null || !$stream->eof()) {
                        throw new RuntimeException('Incomplete preview response.');
                    }
                    break;
                }
                $body .= $chunk;
            }
        } finally {
            $stream->close();
        }
        if (strlen($body) > self::MAX_MESSAGE) {
            throw new RuntimeException('Preview response exceeds 8 MiB. Reduce the snapshot size.');
        }
        $result = Json::decode($body, associative: false);
        if (!$result instanceof \stdClass || ($result->ok ?? false) !== true || !property_exists($result, 'snapshot')) {
            throw new RuntimeException(
                $result instanceof \stdClass && is_string($result->error ?? null)
                    ? $result->error
                    : 'Invalid preview response.',
            );
        }
        if ($result->snapshot === null) {
            return null;
        }
        if (!$result->snapshot instanceof \stdClass || ($result->snapshot->version ?? null) !== Protocol::SNAPSHOT) {
            throw new RuntimeException('Invalid preview snapshot.');
        }
        return $result->snapshot;
    }

    private static function validateResponse(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();
        if ($status === 401) {
            throw new RuntimeException('Pairing expired or invalid. Get a new token from surface go.');
        }
        $server = $response->getHeaderLine('Surface-Preview-Protocol');
        if (
            $status === 426
            || $response->hasHeader('Surface-Preview-Protocol') && $server !== (string) Protocol::PREVIEW
        ) {
            $reason = ctype_digit($server) && strlen($server) <= 5
                ? ' (SDK: ' . $server . ', client: ' . Protocol::PREVIEW . ')'
                : '';
            throw new RuntimeException("Incompatible preview protocol{$reason}. Update Surface Go and the SDK.");
        }
        if ($status !== 200) {
            throw new RuntimeException('Cannot reach the Surface Go preview server.');
        }
    }
}
