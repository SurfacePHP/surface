<?php

declare(strict_types=1);

namespace Surface;

use Closure;
use InvalidArgumentException;
use League\Event\EventDispatcher;
use LogicException;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class App
{
    /** @var Node|Closure(): Node|null */
    private static Node|Closure|null $root = null;
    /** @var array{title: string, width: int, height: int} */
    private static array $window = ['title' => 'SurfacePHP', 'width' => 1024, 'height' => 768];

    /** @var array<string, Node>|null */
    private static ?array $nodes = null;
    private static ?string $colorScheme = null;
    /** @var array<string, bool> */
    private static array $screenOptions = [];
    private static ?Screen $screen = null;
    private static ?PreviewSession $preview = null;
    private static ?LoggerInterface $logger = null;
    private static ?EventDispatcherInterface $events = null;
    private static ?ContainerInterface $container = null;

    public static function setContainer(ContainerInterface $container): void
    {
        self::$container = $container;
    }

    public static function container(): ContainerInterface
    {
        return self::$container ??= new ContainerBuilder();
    }

    public static function setLogger(LoggerInterface $logger): void
    {
        self::$logger = $logger;
    }

    public static function logger(): LoggerInterface
    {
        return self::$logger ??= new Logger('surface', [new ErrorLogHandler(level: Level::Warning)]);
    }

    public static function setEventDispatcher(EventDispatcherInterface $dispatcher): void
    {
        self::$events = $dispatcher;
    }

    public static function events(): EventDispatcherInterface
    {
        return self::$events ??= new EventDispatcher();
    }

    /** @internal Switch the Surface Go launcher to a paired development app. */
    public static function connectPreview(
        string $url,
        #[\SensitiveParameter]
        string $token,
        bool $showHome = false,
        ?ClientInterface $http = null,
        ?PreviewPlugins $plugins = null,
    ): void {
        self::$preview = new PreviewSession($url, $token, $showHome, $http, $plugins);
    }

    /**
     * @internal
     * @return array{'$nshCallback': string}
     */
    public static function registerNshCallback(Closure $callback): array
    {
        return NshCallbacks::register($callback);
    }

    /**
     * @internal
     * @param array<string, array|\stdClass|string|int|float|bool|null> $handle
     */
    public static function releaseNshCallback(array $handle): void
    {
        NshCallbacks::release($handle);
    }

    /**
     * @internal
     * @param list<array|\stdClass|string|int|float|bool|null> $arguments
     */
    public static function queueNshCall(string $method, array $arguments, ?Closure $then): string
    {
        return NshCallbacks::queue($method, $arguments, $then);
    }

    public static function colorScheme(?string $scheme): void
    {
        if ($scheme !== null && !in_array($scheme, ['light', 'dark'], strict: true)) {
            throw new InvalidArgumentException("Invalid application color scheme '{$scheme}'.");
        }
        self::$colorScheme = $scheme;
    }

    /** Subscribe to native screen changes. The first frame has no measurements yet. */
    public static function screen(): ?Screen
    {
        self::$screenOptions['watchScreen'] = true;
        return self::$screen;
    }

    /** @param Node|Closure(): Node $root */
    public static function run(
        Node|Closure $root,
        string $title = 'SurfacePHP',
        int $width = 1024,
        int $height = 768,
        bool $safeArea = true,
        bool $avoidKeyboard = false,
        bool $autoScale = false,
    ): void {
        if (
            trim($title) === ''
            || str_contains($title, "\0")
            || $width < 1
            || $height < 1
            || $width > 16_384
            || $height > 16_384
        ) {
            throw new InvalidArgumentException('Window title or dimensions are invalid.');
        }
        self::$root = $root;
        self::$screenOptions = ScreenData::options($safeArea, $avoidKeyboard, $autoScale);
        self::$screen = null;
        self::$window = ['title' => $title, 'width' => $width, 'height' => $height];
        self::$nodes = null;
    }

    public static function snapshot(): string
    {
        if (self::$preview !== null) {
            return self::$preview->snapshot();
        }
        $root = NodeSnapshot::resolveRoot(
            self::$root ?? throw new LogicException('No Surface application registered.'),
        );

        $nodes = [];
        $snapshot = [
            'version' => Protocol::SNAPSHOT,
            'window' => self::$window,
            'root' => NodeSnapshot::serialize($root, $nodes),
        ];
        $snapshot += self::$screenOptions;
        if (self::$colorScheme !== null) {
            $snapshot['colorScheme'] = self::$colorScheme;
        }
        $calls = NshCallbacks::calls();
        if ($calls !== []) {
            $snapshot['calls'] = $calls;
        } elseif (
            PHP_SAPI === 'embed'
            && self::$preview === null
            && !NshCallbacks::hasHandles()
            && !NativeRequest::hasPending()
        ) {
            // Only the local embedded host consumes this hint. Preview workers
            // must keep polling for edits, reconnects and remote completions.
            $snapshot['idle'] = true;
        }
        $snapshot = json_encode($snapshot, JSON_THROW_ON_ERROR);

        self::$nodes = $nodes;
        NshCallbacks::commitSnapshot();
        ReloadState::checkpoint();

        return $snapshot;
    }

    public static function dispatch(
        string $id,
        string $event,
        array|\stdClass|string|int|float|bool|null $value = null,
    ): string {
        if (self::$preview !== null) {
            if (self::$preview->isHomeEvent($id, $event)) {
                self::$preview->restoreWindow();
                self::$preview = null;
                return self::snapshot();
            }
            return self::$preview->dispatch($id, $event, $value);
        }
        if ($id === '' && $event === '__screen') {
            $screen = Screen::fromNative($value, self::$screenOptions['watchScreen'] ?? false);
            self::$screen = $screen;
            self::events()->dispatch($screen);
            return self::snapshot();
        }
        if ($id === '' && $event === '__service_result') {
            NshCallbacks::complete($value);
            return self::snapshot();
        }
        if ($event === '__nsh_render') {
            return NshRenderers::render($id, $value, self::$nodes, self::$window);
        }
        if ($event === '__nsh_callback') {
            return NodeSnapshot::encode(NshCallbacks::invoke($id, $value), self::$window);
        }
        if ($event === '__nsh_release' && $id === '') {
            NshRenderers::release($value);
            return NodeSnapshot::encode([
                'id' => 'released',
                'type' => 'view',
                'props' => (object) [],
                'children' => [],
            ], self::$window);
        }
        if (self::$nodes === null) {
            self::snapshot();
        }
        $node =
            self::$nodes[$id]
            ?? NshRenderers::node($id)
            ?? throw new InvalidArgumentException("Unknown node ID '{$id}'.");
        $node->handle($event, $value);
        self::events()->dispatch(new UiEvent($id, $event, $value));

        return self::snapshot();
    }

    /** @internal Refresh the UI only when an asynchronous platform call completes. */
    public static function tick(): ?string
    {
        if (self::$preview !== null) {
            return self::$preview->tick();
        }
        $updated = NativeRequest::tick();
        return $updated || NshCallbacks::hasUpdates() ? self::snapshot() : null;
    }
}
