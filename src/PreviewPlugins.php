<?php

declare(strict_types=1);

namespace Surface;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/** @internal Dispatch supported device-plugin calls from a preview snapshot. */
final class PreviewPlugins
{
    /** @var array<string, true> */
    private array $pluginRequests = [];

    /** @var array<string, list<string>> */
    private readonly array $operations;

    /** @param array<string, list<string>|null>|null $installed Null selects the stock Surface Go catalog. */
    public function __construct(?array $installed = null)
    {
        if ($installed === null) {
            $this->operations = self::PLUGINS;
            return;
        }
        $routes = [];
        foreach ($installed as $id => $allowed) {
            $routes[$id] = $allowed ?? self::PLUGINS[$id] ?? self::DEV_PLUGINS[$id] ?? [];
        }
        $this->operations = $routes;
    }

    private const DEV_PLUGINS = [
        'admob' => ['initialize', 'banner', 'hideBanner', 'interstitial', 'rewarded'],
        'firebase' => ['requestPermission', 'register', 'unregister', 'nextEvent'],
        'in_app_purchases' => ['product', 'buy', 'restore', 'reconcile', 'finish'],
        'media_pipeline' => ['photo', 'video'],
        'passkeys' => ['register', 'authenticate'],
        'share_target' => ['peek', 'remove'],
        'social_auth' => ['google', 'apple'],
        'stripe' => ['present'],
    ];

    private const PLUGINS = [
        'device' => ['info'],
        'clipboard' => ['readText', 'writeText'],
        'files' => ['pick', 'pickMany', 'open', 'read', 'close'],
        'notifications' => ['show'],
        'network' => ['status'],
        'secure_storage' => ['set', 'get', 'delete'],
        'camera' => ['isAvailable', 'capture'],
        'biometrics' => ['isAvailable', 'authenticate'],
        'haptics' => ['feedback', 'vibrate', 'pattern'],
        'location' => ['current', 'requestEnable'],
        'share' => ['text', 'files', 'chooseText', 'chooseFiles'],
        'permissions' => ['status', 'request'],
        'qr_scanner' => ['scan'],
        'background_tasks' => ['schedule', 'cancel', 'drain'],
        'ble' => [
            'available',
            'authorize',
            'requestEnable',
            'scan',
            'connect',
            'connectedName',
            'read',
            'write',
            'state',
            'disconnect',
        ],
        'calendar' => ['add', 'show'],
        'contacts' => ['pick', 'add'],
        'force_update' => ['check', 'openStore'],
        'native_maps' => ['open', 'show', 'directions', 'search'],
        'nfc' => ['available', 'requestEnable', 'inspect', 'read', 'write', 'cancel'],
        'screenshots' => ['protect', 'isProtected', 'capture', 'watchRecording', 'nextRecordingChange', 'stopWatching'],
        'shortcuts' => ['set', 'pin', 'remove', 'ids', 'take'],
        'text_to_speech' => ['speak', 'stop', 'isSpeaking'],
    ];

    public function process(\stdClass $snapshot, Closure $deliver): void
    {
        if (is_array($snapshot->calls ?? null)) {
            $normal = [];
            foreach (Json::items($snapshot->calls) as $call) {
                if (!$call instanceof \stdClass) {
                    throw new RuntimeException('Invalid preview service call.');
                }
                if (($call->method ?? null) === 'Preview.plugin') {
                    $this->plugin($call, $deliver);
                } else {
                    $normal[] = $call;
                }
            }
            $snapshot->calls = $normal;
        }
    }

    private function plugin(\stdClass $call, Closure $deliver): void
    {
        if (!is_string($call->id ?? null) || array_key_exists($call->id, $this->pluginRequests)) {
            return;
        }
        $id = $call->id;
        $this->pluginRequests[$id] = true;
        $complete = function (array|\stdClass|string|int|float|bool|null $value, ?string $error) use (
            $id,
            $deliver,
        ): void {
            $result = $error === null
                ? ['id' => $id, 'ok' => true, 'value' => $value]
                : ['id' => $id, 'ok' => false, 'error' => $error];
            try {
                $deliver($result);
            } finally {
                unset($this->pluginRequests[$id]);
            }
        };
        try {
            if (
                !is_array($call->arguments ?? null)
                || !array_is_list($call->arguments)
                || count($call->arguments) !== 3
            ) {
                throw new InvalidArgumentException('Invalid preview plugin arguments.');
            }
            if (
                !is_string($call->arguments[0])
                || !is_string($call->arguments[1])
                || !$call->arguments[2] instanceof \stdClass
            ) {
                throw new InvalidArgumentException('Invalid preview plugin arguments.');
            }
            $plugin = $call->arguments[0];
            $operation = $call->arguments[1];
            $payload = $call->arguments[2];
            if ($operation === 'poll' || !in_array($operation, $this->operations[$plugin] ?? [], strict: true)) {
                throw new InvalidArgumentException(
                    "This preview client does not support {$plugin}.{$operation}. Check the installed plugins and rebuild the client.",
                );
            }
            if (
                $plugin === 'stripe'
                && (
                    !is_string($payload->publishableKey ?? null)
                    || !str_starts_with($payload->publishableKey, 'pk_test_')
                )
            ) {
                throw new InvalidArgumentException('Stripe preview requires a test publishable key.');
            }
            Native::request($plugin, $operation, Json::items(get_object_vars($payload)))->then(
                static fn(array|\stdClass|string|int|float|bool|null $value) => $complete($value, error: null),
                static fn(\Throwable $error) => $complete(null, $error->getMessage()),
            );
        } catch (\Throwable $error) {
            $complete(null, $error->getMessage());
        }
    }
}
