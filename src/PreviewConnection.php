<?php

declare(strict_types=1);

namespace Surface;

use Psr\Http\Client\ClientInterface;
use RuntimeException;

/** @internal Surface Go's authenticated connection to a development server. */
final class PreviewConnection
{
    private ?string $initial;
    private readonly PreviewTransport $transport;
    private readonly PreviewPlugins $plugins;
    private float $nextTick = 0;
    /** @var \SplQueue<array{id: string, ok: bool, value?: mixed, error?: string}> */
    private readonly \SplQueue $replies;
    private readonly \Closure $enqueue;
    private int $consecutiveReplies = 0;
    /** @var array{id: string, ok: bool, value?: mixed, error?: string}|null */
    private ?array $unconfirmed = null;
    private bool $retrying = false;
    private ?string $failure = null;
    private int $failedPolls = 0;
    private ?string $pollId = null;

    public function failure(): ?string
    {
        // A suspended mobile client may lose a single poll. Keep its mounted UI
        // until a fresh snapshot request also fails.
        return $this->failedPolls >= 2 ? $this->failure : null;
    }

    public function __construct(
        string $url,
        #[\SensitiveParameter]
        string $token,
        ?ClientInterface $http = null,
        ?PreviewPlugins $plugins = null,
    ) {
        $this->transport = new PreviewTransport($url, $token, $http);
        $this->plugins = $plugins ?? new PreviewPlugins();
        $this->replies = new \SplQueue();
        // A device request can outlive Home or a new pairing. It still needs
        // to drain its native handle, but must not retain the session or token.
        $queue = \WeakReference::create($this->replies);
        $this->enqueue = static function (array $result) use ($queue): void {
            $queue->get()?->enqueue($result);
        };
        $this->initial = $this->request(['action' => 'snapshot']) ?? throw new RuntimeException(
            'The preview server returned no application.',
        );
    }

    public function snapshot(): string
    {
        if ($this->initial !== null) {
            $snapshot = $this->initial;
            $this->initial = null;
            return $snapshot;
        }
        return $this->request(['action' => 'snapshot']) ?? throw new RuntimeException('No preview snapshot');
    }

    public function dispatch(string $id, string $event, array|\stdClass|string|int|float|bool|null $value): string
    {
        return (
            $this->request([
                'action' => 'event',
                'id' => $id,
                'event' => $event,
                'value' => $value,
            ]) ?? throw new RuntimeException('No preview event result')
        );
    }

    public function tick(): ?string
    {
        NativeRequest::tick();
        $now = microtime(true);
        // Each response can contain one-shot UI commands. Deliver one result
        // per frame and give reload a turn even under continuous device traffic.
        if (
            $this->failure === null
            && !$this->replies->isEmpty()
            && ($this->consecutiveReplies < 4 || $now < $this->nextTick)
        ) {
            ++$this->consecutiveReplies;
            $reply = $this->replies->dequeue();
            $retry = $this->retrying;
            $this->retrying = false;
            try {
                return $this->dispatch('', '__service_result', $reply);
            } catch (RuntimeException|\JsonException $error) {
                // An interrupted POST might have reached the worker. Check the
                // request ID before retrying once, without calling the plugin again.
                $this->unconfirmed = $retry ? null : $reply;
                $this->failure = $error->getMessage();
                $this->nextTick = 0;
                App::logger()->debug('Preview plugin result was not acknowledged.');
                return null;
            }
        }
        if ($now < $this->nextTick) {
            return null;
        }
        $this->consecutiveReplies = 0;
        $this->nextTick = $now + 0.2;
        try {
            // A response lost during reload may have contained the only fresh tree.
            if ($this->unconfirmed !== null) {
                $snapshot = $this->request([
                    'action' => 'snapshot',
                    'checkPluginResult' => $this->unconfirmed['id'],
                ]) ?? throw new RuntimeException('No preview snapshot');
            } else {
                $snapshot = $this->failure === null ? $this->request(['action' => 'tick']) : $this->snapshot();
            }
            $this->failure = null;
            $this->failedPolls = 0;
            return $snapshot;
        } catch (RuntimeException|\JsonException $error) {
            if (++$this->failedPolls === 2) {
                App::logger()->warning('Surface Go preview connection interrupted.');
            }
            $this->failure = $error->getMessage();
            $this->nextTick = microtime(true) + 1;
            return null;
        }
    }

    /** @param array<string, array|\stdClass|string|int|float|bool|null> $payload */
    private function request(array $payload): ?string
    {
        // A reload can outlive the poll that started it. Only a failed poll
        // authorizes the next full snapshot to recover its one-shot calls.
        if ($payload['action'] === 'tick') {
            $this->pollId = bin2hex(random_bytes(16));
            $payload['pollId'] = $this->pollId;
        } elseif ($payload['action'] === 'snapshot' && $this->pollId !== null) {
            $payload['recoverPoll'] = $this->pollId;
        }
        $snapshot = $this->transport->request($payload);
        // Clear before dispatching any device operations, even if one throws.
        if ($payload['action'] !== 'event') {
            $this->pollId = null;
        }
        if ($snapshot === null) {
            return null;
        }
        // A remote worker can be idle while this client still has to poll
        // for edits, reconnection and device-side plugin completions.
        unset($snapshot->idle);
        $pending = is_string($snapshot->pendingPluginResult ?? null) ? $snapshot->pendingPluginResult : null;
        unset($snapshot->pendingPluginResult);
        $this->plugins->process($snapshot, $this->enqueue);
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);
        if (isset($payload['checkPluginResult']) && $this->unconfirmed !== null) {
            if ($pending === $this->unconfirmed['id']) {
                $this->replies->unshift($this->unconfirmed);
                $this->retrying = true;
            }
            $this->unconfirmed = null;
        }
        return $encoded;
    }
}
