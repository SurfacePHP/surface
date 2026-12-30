<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Surface\PreviewConnection;

final class PreviewConnectionTest extends TestCase
{
    public function testRemoteSnapshotCannotSuspendClientPolling(): void
    {
        $responses = [];
        foreach (['initial', 'event', 'reload'] as $id) {
            $responses[] = new Response(200, [], json_encode([
                'ok' => true,
                'snapshot' => ['version' => 1, 'idle' => true, 'root' => ['id' => $id]],
            ], JSON_THROW_ON_ERROR));
        }
        $client = new Client(['handler' => new MockHandler($responses)]);
        $connection = new PreviewConnection('http://localhost:8765', str_repeat('a', times: 43), $client);
        $snapshots = [
            'initial' => $connection->snapshot(),
            'event' => $connection->dispatch('button', 'click', null),
            'reload' => $connection->tick(),
        ];
        foreach ($snapshots as $id => $json) {
            self::assertNotNull($json);
            $snapshot = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($id, $snapshot['root']['id']);
            self::assertArrayNotHasKey('idle', $snapshot);
        }
    }

    public function testStopsAtDeclaredLengthWithoutReadingPastTheBody(): void
    {
        $json = '{"ok":true,"snapshot":{"version":1,"root":{"id":"paired"}}}';
        $stream = Utils::streamFor($json);
        $body = FnStream::decorate($stream, [
            'read' => static function (int $size) use ($stream): string {
                $chunk = $stream->read(min(7, $size));
                self::assertNotSame('', $chunk);
                return $chunk;
            },
        ]);
        $client = new Client(['handler' => new MockHandler([
            new Response(200, ['Content-Length' => (string) strlen($json)], $body),
        ])]);
        $connection = new PreviewConnection('http://localhost:8765', str_repeat('a', times: 43), $client);
        self::assertStringContainsString('paired', $connection->snapshot());
    }

    public function testRejectsTruncatedPreviewBodyEvenIfJsonIsValid(): void
    {
        $client = new Client(['handler' => new MockHandler([
            new Response(200, ['Content-Length' => '100'], '{"ok":true,"snapshot":null}'),
        ])]);
        $this->expectExceptionMessage('Incomplete preview response.');
        new PreviewConnection('http://localhost:8765', str_repeat('a', times: 43), $client);
    }

    public function testPsrHttpClientCanBeInjected(): void
    {
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"ok":true,"snapshot":{"version":1,"root":{"id":"initial"}}}'),
            new Response(200, [], '{"ok":true,"snapshot":{"version":1,"root":{"id":"updated"}}}'),
        ]));
        $handler->push(Middleware::history($history));
        $token = str_repeat('a', times: 43);
        $connection = new PreviewConnection('http://127.0.0.1:8765', $token, new Client(['handler' => $handler]));

        self::assertSame('initial', json_decode($connection->snapshot(), associative: true)['root']['id']);
        self::assertSame(
            'updated',
            json_decode($connection->dispatch('button', 'click', null), associative: true)['root']['id'],
        );
        self::assertCount(2, $history);
        $request = $history[1]['request'];
        self::assertSame('1', $request->getHeaderLine('Surface-Preview-Protocol'));
        self::assertStringContainsString('adaptive-ui', $request->getHeaderLine('Surface-Preview-Features'));
        self::assertStringContainsString('window-controls', $request->getHeaderLine('Surface-Preview-Features'));
        self::assertSame('Bearer ' . $token, $request->getHeaderLine('Authorization'));
        self::assertSame(
            ['action' => 'event', 'id' => 'button', 'event' => 'click', 'value' => null],
            json_decode((string) $request->getBody(), associative: true),
        );
    }

    public function testIncompatibleServerIsRejectedBeforeRendering(): void
    {
        $client = new Client(['handler' => new MockHandler([
            new Response(200, ['Surface-Preview-Protocol' => '2'], '{"ok":true,"snapshot":{}}'),
        ])]);
        $this->expectExceptionMessage('Incompatible preview protocol (SDK: 2, client: 1)');
        new PreviewConnection('http://127.0.0.1:8765', str_repeat('a', times: 43), $client);
    }

    public function testReconnectRequestsFullSnapshotInsteadOfReplayingEvents(): void
    {
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"ok":true,"snapshot":{"version":1,"root":{"id":"before"}}}'),
            new Response(503),
            new Response(503),
            new Response(200, [], '{"ok":true,"snapshot":{"version":1,"root":{"id":"after"}}}'),
        ]));
        $handler->push(Middleware::history($history));
        $session = new Surface\PreviewSession('http://localhost:8765', str_repeat('a', times: 43), true, new Client([
            'handler' => $handler,
        ]));
        self::assertStringContainsString('before', $session->snapshot());
        self::assertNull($session->tick());
        usleep(1_050_000);
        $offline = json_decode($session->tick())->root->children[1]->children[0];
        self::assertStringContainsString('Reconnecting', $offline->props->text);
        self::assertSame([], $offline->children);
        self::assertNull($session->tick());
        usleep(1_050_000);
        self::assertStringContainsString('after', $session->tick());
        self::assertSame('snapshot', json_decode((string) $history[2]['request']->getBody())->action);
        self::assertSame('snapshot', json_decode((string) $history[3]['request']->getBody())->action);
        $poll = json_decode((string) $history[1]['request']->getBody());
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $poll->pollId);
        foreach ([2, 3] as $index) {
            $retry = json_decode((string) $history[$index]['request']->getBody(), associative: true);
            self::assertSame(['action' => 'snapshot', 'recoverPoll' => $poll->pollId], $retry);
        }
    }

    public function testSuccessfulPollCannotBeRecoveredAfterDelivery(): void
    {
        $history = [];
        $frame = new Response(200, [], '{"ok":true,"snapshot":{"version":1,"root":{"id":"initial"}}}');
        $handler = HandlerStack::create(new MockHandler([
            $frame,
            new Response(200, [], '{"ok":true,"snapshot":null}'),
            new Response(200, [], '{"ok":true,"snapshot":{"version":1,"root":{"id":"fresh"}}}'),
        ]));
        $handler->push(Middleware::history($history));
        $connection = new PreviewConnection('http://localhost:8765', str_repeat('a', 43), new Client([
            'handler' => $handler,
        ]));
        $connection->snapshot();
        self::assertNull($connection->tick());
        self::assertSame('fresh', json_decode($connection->snapshot())->root->id);
        $request = json_decode((string) $history[2]['request']->getBody(), associative: true);
        self::assertSame(['action' => 'snapshot'], $request);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHomeRestoresWindowOverridesWithoutReplayingActions(): void
    {
        $snapshot = [
            'version' => 1,
            'root' => ['id' => 'preview'],
            'calls' => [
                ['method' => 'Screen.brightness', 'arguments' => [0.3]],
                ['method' => 'Screen.privacyShield', 'arguments' => [true]],
                ['method' => 'Screen.pictureInPicture', 'arguments' => [16, 9]],
            ],
        ];
        $response = new Response(200, [], json_encode(['ok' => true, 'snapshot' => $snapshot], JSON_THROW_ON_ERROR));
        Surface\App::run(new Surface\Text('launcher', 'Home'));
        Surface\App::connectPreview('http://localhost:8765', str_repeat('a', times: 43), true, new Client([
            'handler' => new MockHandler([$response]),
        ]));
        $home = json_decode(Surface\App::snapshot())->root->children[0]->children[1]->id;
        $launcher = json_decode(Surface\App::dispatch($home, 'click'), associative: true);
        self::assertSame('launcher', $launcher['root']['id']);
        self::assertSame(
            [
                'Screen.brightness' => [null],
                'Screen.privacyShield' => [false],
            ],
            array_column($launcher['calls'], 'arguments', 'method'),
        );
    }

    public function testOversizedResponsesAreRejected(): void
    {
        $client = new Client(['handler' => new MockHandler([new Response(
            200,
            [],
            str_repeat('x', (8 * 1024 * 1024) + 1),
        )])]);
        $this->expectExceptionMessage('Preview response exceeds 8 MiB');
        new PreviewConnection('http://127.0.0.1:8765', str_repeat('a', times: 43), $client);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPluginResultReturnsToPreviewServer(): void
    {
        require __DIR__ . '/fixtures/native-call-host.php';
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(
                200,
                [],
                '{"ok":true,"snapshot":{"version":1,"root":{"id":"initial"},"calls":[{"id":"device-call","method":"Preview.plugin","arguments":["device","info",{}]}]}}',
            ),
            new Response(200, [], '{"ok":true,"snapshot":{"version":1,"root":{"id":"updated"}}}'),
        ]));
        $handler->push(Middleware::history($history));
        $connection = new PreviewConnection('http://127.0.0.1:8765', str_repeat('a', times: 43), new Client([
            'handler' => $handler,
        ]));

        self::assertSame([], json_decode($connection->snapshot(), associative: true)['calls']);
        self::assertSame('updated', json_decode($connection->tick(), associative: true)['root']['id']);
        self::assertCount(2, $history);
        $body = json_decode((string) $history[1]['request']->getBody(), associative: true);
        self::assertSame('__service_result', $body['event']);
        self::assertSame('device-call', $body['value']['id']);
        self::assertTrue($body['value']['ok']);
        self::assertSame('linux', $body['value']['value']['platform']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHomeDiscardsPendingDeviceReplies(): void
    {
        require __DIR__ . '/fixtures/native-request-host.php';
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([
                'ok' => true,
                'snapshot' => [
                    'version' => 1,
                    'root' => ['id' => 'paired'],
                    'calls' => [[
                        'id' => 'late-device-result',
                        'method' => 'Preview.plugin',
                        'arguments' => ['example', 'start', ['id' => 'later']],
                    ]],
                ],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], '{"ok":true,"snapshot":{"version":1,"root":{"id":"unexpected"}}}'),
        ]));
        $handler->push(Middleware::history($history));
        $http = new Client(['handler' => $handler]);
        $reference = WeakReference::create($http);
        Surface\App::run(new Surface\Text('launcher', 'Local'));
        Surface\App::connectPreview(
            'http://localhost:8765',
            str_repeat('a', 43),
            true,
            $http,
            new Surface\PreviewPlugins(['example' => ['start']]),
        );
        unset($http);
        $home = json_decode(Surface\App::snapshot())->root->children[0]->children[1]->id;
        Surface\App::dispatch($home, 'click');
        gc_collect_cycles();
        $released = $reference->get() === null;
        self::assertNull(Surface\App::tick());
        self::assertSame('launcher', json_decode(Surface\App::tick())->root->id);
        self::assertNull(Surface\App::tick());
        self::assertCount(1, $history, 'Leaving the preview must stop delivery to the old server.');
        self::assertTrue($released, 'A pending native operation retained the paired HTTP client.');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConcurrentDeviceResultsPreserveBothServiceCalls(): void
    {
        require __DIR__ . '/fixtures/native-call-host.php';
        $calls = [];
        $replies = [];
        foreach (['one', 'two'] as $id) {
            $calls[] = ['id' => $id, 'method' => 'Preview.plugin', 'arguments' => ['device', 'info', (object) []]];
            $replies[] = new Response(200, [], json_encode([
                'ok' => true,
                'snapshot' => [
                    'version' => 1,
                    'root' => ['id' => "result-$id"],
                    'calls' => [['id' => "call-$id", 'method' => 'Screen.keepAwake', 'arguments' => [$id === 'one']]],
                ],
            ], JSON_THROW_ON_ERROR));
        }
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([
                'ok' => true,
                'snapshot' => [
                    'version' => 1,
                    'root' => ['id' => 'paired'],
                    'calls' => $calls,
                ],
            ], JSON_THROW_ON_ERROR)),
            ...$replies,
        ]));
        $handler->push(Middleware::history($history));
        $connection = new PreviewConnection('http://localhost:8765', str_repeat('a', 43), new Client([
            'handler' => $handler,
        ]));
        self::assertSame([], json_decode($connection->snapshot())->calls);
        foreach (['one', 'two'] as $index => $id) {
            $response = json_decode($connection->tick(), flags: JSON_THROW_ON_ERROR);
            self::assertSame("result-$id", $response->root->id);
            self::assertSame("call-$id", $response->calls[0]->id);
            self::assertCount($index + 2, $history);
            $request = json_decode((string) $history[$index + 1]['request']->getBody());
            self::assertSame($id, $request->value->id);
        }
        self::assertFalse(Surface\NativeRequest::tick());
    }

    public function testUnsupportedPluginChainLeavesTimeForReload(): void
    {
        $responses = [];
        for ($i = 0; $i < 5; ++$i) {
            $responses[] = new Response(200, [], json_encode([
                'ok' => true,
                'snapshot' => [
                    'version' => 1,
                    'root' => ['id' => "frame-$i"],
                    'calls' => [[
                        'id' => "missing-$i",
                        'method' => 'Preview.plugin',
                        'arguments' => ['unavailable', 'start', (object) []],
                    ]],
                ],
            ], JSON_THROW_ON_ERROR));
        }
        $responses[] = new Response(200, [], '{"ok":true,"snapshot":{"version":1,"root":{"id":"reload"}}}');
        $responses[] = new Response(200, [], '{"ok":true,"snapshot":{"version":1,"root":{"id":"final"}}}');
        $history = [];
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $connection = new PreviewConnection('http://localhost:8765', str_repeat('a', 43), new Client([
            'handler' => $handler,
        ]));
        self::assertSame('frame-0', json_decode($connection->snapshot())->root->id);
        self::assertCount(1, $history, 'Unsupported calls must not recurse into the transport.');
        foreach (['frame-1', 'frame-2', 'frame-3', 'frame-4', 'reload', 'final'] as $index => $id) {
            self::assertSame($id, json_decode($connection->tick())->root->id);
            $request = json_decode((string) $history[$index + 1]['request']->getBody());
            if ($id === 'reload') {
                self::assertSame('tick', $request->action);
            } else {
                self::assertSame('__service_result', $request->event);
                self::assertFalse($request->value->ok);
                self::assertSame('missing-' . min($index, 4), $request->value->id);
            }
        }
    }

    public function testLostPluginReplyRequiresConfirmationFromTheCurrentWorker(): void
    {
        $id = str_repeat('a', 32);
        $frame = static fn(string $name, array $fields = []) => new Response(200, [], json_encode([
            'ok' => true,
            'snapshot' => ['version' => 1, 'root' => ['id' => $name]] + $fields,
        ], JSON_THROW_ON_ERROR));
        $initial = [
            'calls' => [[
                'id' => $id,
                'method' => 'Preview.plugin',
                'arguments' => ['unavailable', 'read', (object) []],
            ]],
        ];
        foreach ([$id, str_repeat('b', 32), null, true, [$id], (object) ['id' => $id]] as $pending) {
            $history = [];
            $handler = HandlerStack::create(new MockHandler([
                $frame('start', $initial),
                new Response(503),
                $frame('restored', $pending === null ? [] : ['pendingPluginResult' => $pending]),
                $pending === $id ? $frame('accepted') : new Response(200, [], '{"ok":true,"snapshot":null}'),
            ]));
            $handler->push(Middleware::history($history));
            $connection = new PreviewConnection('http://localhost:8765', str_repeat('a', 43), new Client([
                'handler' => $handler,
            ]));
            $connection->snapshot();
            self::assertNull($connection->tick());
            self::assertCount(2, $history);
            $snapshot = json_decode($connection->tick(), flags: JSON_THROW_ON_ERROR);
            self::assertSame('restored', $snapshot->root->id);
            self::assertObjectNotHasProperty('pendingPluginResult', $snapshot);
            $query = json_decode((string) $history[2]['request']->getBody(), true);
            self::assertSame(['action' => 'snapshot', 'checkPluginResult' => $id], $query);
            if ($pending === $id) {
                self::assertSame('accepted', json_decode($connection->tick())->root->id);
                self::assertSame(
                    (string) $history[1]['request']->getBody(),
                    (string) $history[3]['request']->getBody(),
                );
            } else {
                self::assertNull($connection->tick());
                if (isset($history[3])) {
                    self::assertSame('tick', json_decode((string) $history[3]['request']->getBody())->action);
                }
            }
        }
    }
}
