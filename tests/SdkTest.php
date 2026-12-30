<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Surface\AdaptivePane;
use Surface\App;
use Surface\Button;
use Surface\Checkbox;
use Surface\Column;
use Surface\Icon;
use Surface\Image;
use Surface\Input;
use Surface\Navigator;
use Surface\Nsh;
use Surface\Progress;
use Surface\Row;
use Surface\Screen;
use Surface\Signal;
use Surface\Slider;
use Surface\Spacer;
use Surface\Storage;
use Surface\SystemWindow;
use Surface\Text;
use Symfony\Component\DependencyInjection\ContainerBuilder;

require_once __DIR__ . '/fixtures/di/TestService.php';
require_once __DIR__ . '/fixtures/di/TestImplementation.php';
require_once __DIR__ . '/fixtures/di/TestConsumer.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SdkTest extends TestCase
{
    /** @param class-string<Throwable> $exception */
    private static function assertThrows(string $exception, Closure $call): void
    {
        try {
            $call();
        } catch (Throwable $error) {
            self::assertInstanceOf($exception, $error);
            return;
        }
        self::fail("Expected {$exception}");
    }

    private static function root(string $snapshot): array
    {
        $data = json_decode($snapshot, associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $data['version']);
        return $data['root'];
    }

    public function testApplicationWindowAndInitialization(): void
    {
        self::assertThrows(LogicException::class, App::snapshot(...));
        self::assertThrows(LogicException::class, static fn() => App::dispatch('none', 'click'));
        App::run(new Text('window', 'Window'), title: 'My app', width: 800, height: 600);
        self::assertSame(
            ['title' => 'My app', 'width' => 800, 'height' => 600],
            json_decode(App::snapshot(), associative: true)['window'],
        );
        self::assertThrows(InvalidArgumentException::class, static fn() => App::run(new Text('x', 'x'), width: 0));
    }

    public function testSafeAreaOptOutSurvivesEventsAndResetsForNewApps(): void
    {
        $button = new Button('edge', 'Tap', static fn() => null);
        App::run($button, safeArea: false);
        self::assertFalse(json_decode(App::snapshot(), associative: true)['safeArea']);
        self::assertFalse(json_decode(App::dispatch('edge', 'click'), associative: true)['safeArea']);
        App::run($button);
        self::assertArrayNotHasKey('safeArea', json_decode(App::snapshot(), associative: true));
    }

    public function testScreenChangesDriveAdaptiveLayouts(): void
    {
        App::run(
            static fn() => new Text('layout', App::screen()?->breakpoint() ?? 'Initial'),
            avoidKeyboard: true,
            autoScale: true,
        );
        $first = json_decode(App::snapshot(), associative: true);
        self::assertTrue($first['watchScreen']);
        self::assertTrue($first['avoidKeyboard']);
        self::assertTrue($first['autoScale']);
        $state = [
            'width' => 390,
            'height' => 844,
            'scale' => 3,
            'fontScale' => 1,
            'safeArea' => ['top' => 59, 'right' => 0, 'bottom' => 34, 'left' => 0],
            'reservedRegions' => [],
            'horizontalSizeClass' => 'compact',
            'verticalSizeClass' => 'regular',
            'keyboardHeight' => 300,
            'keyboardDuration' => 250,
            'lifecycle' => 'active',
            'dark' => true,
            'rtl' => false,
            'screenReader' => false,
            'reduceMotion' => true,
        ];
        self::assertStringContainsString('"text":"compact"', App::dispatch('', '__screen', $state));
        $screen = App::screen();
        self::assertNotNull($screen);
        self::assertSame(751.0, $screen->availableHeight());
        self::assertSame(485.0, $screen->availableHeight(avoidKeyboard: true));
        $state['width'] = 1_000;
        $state['uiScale'] = 1.3;
        $bounds = ['x' => 490, 'y' => 0, 'width' => 20, 'height' => 844];
        $state['reservedRegions'][] = ['kind' => 'occlusion'] + $bounds;
        $state['foldingFeatures'][] = ['type' => 'hinge', 'state' => 'flat', 'separating' => true] + $bounds;
        self::assertStringContainsString('"text":"expanded"', App::dispatch('', '__screen', $state));
        self::assertTrue(App::screen()?->landscape());
        self::assertSame(26.0, App::screen()?->scaled(20));
        self::assertSame('occlusion', App::screen()?->reservedRegions[0]['kind']);
        self::assertSame(1.3, App::screen()?->uiScale);
        self::assertTrue(App::screen()?->foldingFeatures[0]->vertical());
        $primary = new Text('first', 'First');
        $detail = new Text('second', 'Second');
        $split = AdaptivePane::layout('split', $primary, $detail);
        self::assertInstanceOf(Row::class, $split);
        self::assertEqualsWithDelta(20 / 1.3, $split->props()['spacing'], 0.001);
        self::assertSame($detail, $split->children()[1]->children()[0]);
        $state['rtl'] = true;
        $state['safeArea']['right'] = 20;
        $state['foldingFeatures'][0]['x'] = 375;
        App::dispatch('', '__screen', $state);
        $rtl = AdaptivePane::layout('rtl', $primary, $detail);
        self::assertStringContainsString('w-[450px]', $rtl->children()[0]->class);
        $state['foldingFeatures'][0]['separating'] = false;
        self::assertThrows(InvalidArgumentException::class, static fn() => App::dispatch('', '__screen', $state));
        $state['foldingFeatures'] = [];
        App::dispatch('', '__screen', $state);
        self::assertSame([], App::screen()?->foldingFeatures);
        self::assertInstanceOf(Row::class, AdaptivePane::layout('wide', $primary, $detail));
        $state['width'] = 390;
        $state['multiWindow'] = true;
        $state['tablet'] = true;
        App::dispatch('', '__screen', $state);
        self::assertTrue(App::screen()?->tablet);
        self::assertTrue(App::screen()?->multiWindow);
        self::assertSame([$detail], AdaptivePane::layout('narrow', $primary, $detail, showDetail: true)->children());
        $state['foldingFeatures'] = [[
            'type' => 'fold',
            'state' => 'halfOpened',
            'separating' => true,
            'x' => 0,
            'y' => 390,
            'width' => 390,
            'height' => 0,
        ]];
        App::dispatch('', '__screen', $state);
        $tabletop = AdaptivePane::layout('tabletop', $primary, $detail);
        self::assertInstanceOf(Column::class, $tabletop);
        self::assertCount(2, $tabletop->children());
        $state['safeArea']['top'] = -1;
        self::assertThrows(InvalidArgumentException::class, static fn() => App::dispatch('', '__screen', $state));
        self::assertThrows(InvalidArgumentException::class, static fn() => Screen::presentation(orientations: ['up']));
    }

    public function testInvalidWindowCommandsNeverReachThePlatform(): void
    {
        App::run(new Text('home', 'Home'));
        self::assertThrows(InvalidArgumentException::class, static fn() => SystemWindow::brightness(NAN));
        self::assertThrows(InvalidArgumentException::class, static fn() => SystemWindow::brightness(1.1));
        self::assertThrows(InvalidArgumentException::class, static fn() => SystemWindow::pictureInPicture(24, 10));
        self::assertThrows(InvalidArgumentException::class, static fn() => SystemWindow::gestureExclusion([
            ['x' => 0, 'y' => 0, 'width' => 0, 'height' => 20],
        ]));
        self::assertArrayNotHasKey('calls', json_decode(App::snapshot(), associative: true));
    }

    public function testGenericNshComponentEvents(): void
    {
        // Generic NSH component node.
        $nshEvents = [];
        App::run(new Nsh(
            'native',
            'Button',
            attributes: ['disabled' => false, 'accessibilityLabel' => 'Native', 'hitSlop' => 8],
            children: [new Text('native-label', 'Native button')],
            class: 'rounded-md bg-primary px-4 py-2',
            handlers: [
                'press' => static function (mixed $value) use (&$nshEvents): void {
                    $nshEvents[] = $value;
                },
            ],
        ));
        $nsh = self::root(App::snapshot());
        self::assertSame('nsh', $nsh['type']);
        self::assertSame('Button', $nsh['props']['component']);
        self::assertSame(
            ['disabled' => false, 'accessibilityLabel' => 'Native', 'hitSlop' => 8],
            $nsh['props']['attributes'],
        );
        self::assertSame(['press'], $nsh['props']['events']);
        self::assertSame('rounded-md bg-primary px-4 py-2', $nsh['props']['class']);
        self::assertSame('native-label', $nsh['children'][0]['id']);
        App::dispatch('native', 'press', ['key' => 'Enter', 'alt' => false]);
        self::assertSame([['key' => 'Enter', 'alt' => false]], $nshEvents);
        App::dispatch('native', 'press');
        self::assertSame([['key' => 'Enter', 'alt' => false], null], $nshEvents);
        self::assertThrows(InvalidArgumentException::class, static fn() => App::dispatch('native', 'change', true));
    }

    public function testNshSlotsAndServiceCalls(): void
    {
        // `attributes` defaults to an empty JSON object, not an empty array.
        App::run(new Nsh('plain-nsh', 'View'));
        $plainNsh = App::snapshot();
        self::assertSame([], self::root($plainNsh)['props']['attributes']);
        self::assertSame([], self::root($plainNsh)['props']['events']);
        self::assertTrue(str_contains($plainNsh, '"attributes":{}'));
        App::run(new Nsh('check-slot', 'Checkbox', slots: [
            'indicator' => new Text('check-indicator', '✓'),
        ]));
        self::assertSame('indicator', self::root(App::snapshot())['children'][0]['props']['slot']);
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('bad-slot', 'Checkbox', slots: [
            'indicator' => 'text',
        ]));
        $callResult = null;
        $callId = Nsh::call('Clipboard.readText', then: static function (mixed $value, ?string $error) use (
            &$callResult,
        ): void {
            $callResult = [$value, $error];
        });
        $callSnapshot = json_decode(App::snapshot(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            [['id' => $callId, 'method' => 'Clipboard.readText', 'arguments' => []]],
            $callSnapshot['calls'],
        );
        self::assertArrayNotHasKey('calls', json_decode(App::snapshot(), associative: true));
        App::dispatch('', '__service_result', ['id' => $callId, 'ok' => true, 'value' => 'NSH clipboard']);
        self::assertSame(['NSH clipboard', null], $callResult);
        self::assertThrows(InvalidArgumentException::class, static fn() => App::dispatch('', '__service_result', [
            'id' => $callId,
            'ok' => true,
        ]));
        $refId = Nsh::ref('check-slot')->scrollTo(10, 20, false);
        self::assertSame(
            [['id' => $refId, 'method' => 'Element.scrollTo', 'arguments' => ['check-slot', 10, 20, false]]],
            json_decode(App::snapshot(), associative: true, flags: JSON_THROW_ON_ERROR)['calls'],
        );
        App::dispatch('', '__service_result', ['id' => $refId, 'ok' => true, 'value' => null]);
        $focus = Nsh::ref('check-slot')->focusInPlace();
        $scroll = Nsh::ref('viewport')->scrollBy(-2.5, 12);
        self::assertSame(
            [
                ['id' => $focus, 'method' => 'Element.focusInPlace', 'arguments' => ['check-slot']],
                ['id' => $scroll, 'method' => 'Element.scrollBy', 'arguments' => ['viewport', -2.5, 12]],
            ],
            json_decode(App::snapshot(), associative: true, flags: JSON_THROW_ON_ERROR)['calls'],
        );
        foreach ([$focus, $scroll] as $id) {
            App::dispatch('', '__service_result', ['id' => $id, 'ok' => true, 'value' => null]);
        }
        $componentCall = Nsh::componentRef('editor')->call('setValue', ['New content']);
        self::assertSame(
            [[
                'id' => $componentCall,
                'method' => 'Component.call',
                'arguments' => ['editor', 'setValue', 'New content'],
            ]],
            json_decode(App::snapshot(), associative: true, flags: JSON_THROW_ON_ERROR)['calls'],
        );
        App::dispatch('', '__service_result', ['id' => $componentCall, 'ok' => true, 'value' => null]);
        self::assertTrue(new Nsh('editor', 'Editor', componentRef: true)->props()['componentRef']);
    }

    public function testRendererAndNativeCallbacks(): void
    {
        $renderedCount = new Signal(0);
        App::run(static fn() => new Nsh('markdown', 'TextView', renderers: [
            'renderCodeBlock' => static fn($code, $prefix) => new Button(
                'action',
                $code['label'] . ': ' . $renderedCount->get(),
                static fn() => $renderedCount->set($renderedCount->get() + 1),
            ),
        ]));
        self::assertSame(['renderCodeBlock'], self::root(App::snapshot())['props']['renderers']);
        $renderRequest = ['instance' => '1', 'renderer' => 'renderCodeBlock', 'data' => ['label' => 'Code']];
        self::assertSame('@nsh:1:action', self::root(App::dispatch('markdown', '__nsh_render', $renderRequest))['id']);
        self::assertSame('markdown', self::root(App::dispatch('@nsh:1:action', 'click'))['id']);
        self::assertSame(
            'Code: 1',
            self::root(App::dispatch('markdown', '__nsh_render', $renderRequest))['props']['text'],
        );
        self::assertSame(
            '@nsh:2:action',
            self::root(App::dispatch('markdown', '__nsh_render', array_replace($renderRequest, [
                'instance' => '2',
            ])))['id'],
        );
        App::dispatch('', '__nsh_release', ['instance' => '1']);
        self::assertThrows(InvalidArgumentException::class, static fn() => App::dispatch('@nsh:1:action', 'click'));
        App::dispatch('@nsh:2:action', 'click');
        self::assertSame(2, $renderedCount->get());
        App::dispatch('', '__nsh_release', ['instance' => '2']);
        $nativeCallback = Nsh::callback(static fn($value) => strtoupper($value));
        self::assertSame(
            'HELLO',
            self::root(App::dispatch($nativeCallback['$nshCallback'], '__nsh_callback', ['hello']))['props']['value'],
        );
        Nsh::releaseCallback($nativeCallback);
        self::assertThrows(InvalidArgumentException::class, static fn() => App::dispatch(
            $nativeCallback['$nshCallback'],
            '__nsh_callback',
            ['hello'],
        ));
    }

    public function testNshConstructorValidation(): void
    {
        // Constructor validation.
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('x', ''));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('x', ' Button'));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('x', "Button\0"));
        self::assertThrows(
            InvalidArgumentException::class,
            static fn() => new Nsh('x', 'Button', attributes: ['a', 'b']),
        );
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('x', 'Button', attributes: [
            'class' => 'nope',
        ]));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('x', 'Button', attributes: [
            'component' => 'nope',
        ]));
        self::assertThrows(
            InvalidArgumentException::class,
            static fn() => new Nsh('x', 'Button', attributes: ['children' => []]),
        );
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('x', 'Button', attributes: [
            'n' => INF,
        ]));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('x', 'Button', attributes: [
            'n' => NAN,
        ]));
        self::assertThrows(
            InvalidArgumentException::class,
            static fn() => new Nsh('x', 'Button', attributes: ['node' => new Text('t', 't')]),
        );
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('x', 'Button', attributes: [
            '' => 'empty-key',
        ]));
        self::assertThrows(
            InvalidArgumentException::class,
            static fn() => new Nsh('x', 'Button', children: ['not a node']),
        );
        self::assertThrows(
            InvalidArgumentException::class,
            static fn() => new Nsh('x', 'Button', children: ['k' => new Text('t', 't')]),
        );
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('x', 'Button', handlers: [
            'press' => 'not a closure',
        ]));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('x', 'Button', handlers: [
            '' => static fn() => null,
        ]));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Nsh('x', 'Button', handlers: [
            0 => static fn() => null,
        ]));
    }

    public function testCounterExample(): void
    {
        require dirname(__DIR__) . '/examples/counter.php';
        self::assertSame(
            [
                'id' => 'counter',
                'type' => 'column',
                'props' => ['spacing' => 8, 'padding' => 16],
                'children' => [
                    ['id' => 'count', 'type' => 'text', 'props' => ['text' => 'Count: 0'], 'children' => []],
                    ['id' => 'increment', 'type' => 'button', 'props' => ['text' => 'Increment'], 'children' => []],
                ],
            ],
            self::root(App::snapshot()),
        );
        self::assertSame('Count: 0', self::root(App::snapshot())['children'][0]['props']['text']);
        self::assertSame('Count: 1', self::root(App::dispatch('increment', 'click'))['children'][0]['props']['text']);
        self::assertSame('Count: 2', self::root(App::dispatch('increment', 'click'))['children'][0]['props']['text']);
    }

    public function testShortcutExample(): void
    {
        require dirname(__DIR__) . '/examples/nsh-shortcut/app.php';
        self::assertSame('ShortcutInput', self::root(App::snapshot())['children'][1]['props']['component']);
        $frame = self::root(App::dispatch('recorder', 'change', ['value' => 'ctrl+k']));
        self::assertSame('Recorded: ctrl+k', $frame['children'][2]['props']['text']);
        $frame = self::root(App::dispatch('recorder', 'change', ['value' => '']));
        self::assertSame('Unassigned', $frame['children'][2]['props']['text']);
    }

    public function testFormsExample(): void
    {
        require dirname(__DIR__) . '/examples/forms.php';
        $form = self::root(App::snapshot());
        self::assertSame(['value' => '', 'placeholder' => 'Your name'], $form['children'][1]['props']);
        self::assertSame(['text' => 'Subscribe to updates', 'value' => false], $form['children'][2]['props']);
        self::assertSame('row', $form['children'][3]['type']);
        $form = self::root(App::dispatch('name', 'change', '世界'));
        self::assertSame('世界', $form['children'][1]['props']['value']);
        $form = self::root(App::dispatch('subscribe', 'change', true));
        self::assertTrue($form['children'][2]['props']['value']);
        self::assertSame('Hello 世界! Subscribed.', $form['children'][3]['children'][1]['props']['text']);
        foreach ([
            ['name',      'change', true],
            ['subscribe', 'change', 'true'],
            ['subscribe', 'click',  null],
            ['reset',     'click',  false],
            ['heading',   'click',  null],
            ['absent',    'click',  null],
        ] as [$id, $event, $value]) {
            self::assertThrows(InvalidArgumentException::class, static fn() => App::dispatch($id, $event, $value));
        }
        self::assertSame($form, self::root(App::snapshot()));
        $form = self::root(App::dispatch('reset', 'click'));
        self::assertSame('', $form['children'][1]['props']['value']);
        self::assertFalse($form['children'][2]['props']['value']);
    }

    public function testKeyedListUpdates(): void
    {
        $items = new Signal(['a', 'b', 'c']);
        $clicked = new Signal([]);
        App::run(
            static fn() => new Column('list', [
                ...array_map(static fn($item) => new Button("item-{$item}", $item, static function () use (
                    $item,
                    $items,
                    $clicked,
                ): void {
                    $clicked->value[] = $item;
                    $items->set(array_values(array_filter($items->get(), static fn($id) => $id !== $item)));
                }), $items->get()),
                new Button('reverse', 'Reverse', static fn() => $items->set(array_reverse($items->get()))),
            ]),
        );
        self::assertSame(
            ['item-a', 'item-b', 'item-c', 'reverse'],
            array_column(self::root(App::snapshot())['children'], 'id'),
        );
        self::assertSame(
            ['item-c', 'item-b', 'item-a', 'reverse'],
            array_column(self::root(App::dispatch('reverse', 'click'))['children'], 'id'),
        );
        self::assertSame(
            ['item-c', 'item-a', 'reverse'],
            array_column(self::root(App::dispatch('item-b', 'click'))['children'], 'id'),
        );
        self::assertThrows(InvalidArgumentException::class, static fn() => App::dispatch('item-b', 'click'));
        self::assertSame(
            ['item-a', 'reverse'],
            array_column(self::root(App::dispatch('item-c', 'click'))['children'], 'id'),
        );
        self::assertSame(['b', 'c'], $clicked->get());
    }

    public function testNodeAndSnapshotValidation(): void
    {
        self::assertThrows(InvalidArgumentException::class, static fn() => new Text('', 'Empty ID'));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Text(' id ', 'Whitespace ID'));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Row('invalid', ['not a node']));
        self::assertThrows(
            InvalidArgumentException::class,
            static fn() => new Column('invalid', ['key' => new Text('x', 'x')]),
        );
        self::assertThrows(InvalidArgumentException::class, static fn() => new Row('invalid', spacing: -1));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Row('invalid', padding: INF));
        App::run(new Column('duplicate', [new Row('nested', [new Text('duplicate', 'Duplicate')])]));
        self::assertThrows(InvalidArgumentException::class, App::snapshot(...));
        App::run(static fn() => 42);
        self::assertThrows(UnexpectedValueException::class, App::snapshot(...));
        App::run(new Text('unicode', 'Hello "世界"'));
        self::assertSame('Hello "世界"', self::root(App::snapshot())['props']['text']);
        App::run(new Text('bad-utf8', "\xFF"));
        self::assertThrows(JsonException::class, App::snapshot(...));
        App::run(new Button('fail', 'Fail', static fn() => throw new DomainException('Click failed')));
        self::assertThrows(DomainException::class, static fn() => App::dispatch('fail', 'click'));
    }

    public function testControls(): void
    {
        $value = new Signal(0.5);
        $clicks = new Signal(0);
        App::run(
            static fn() => new Column('controls', [
                new Text('title', 'Volume', fontSize: 18.5),
                new Spacer('gap', 12),
                new Slider('slider', $value->get(), $value->set(...), min: 0, max: 1, step: 0.25),
                new Progress('progress', $value->get(), max: 1),
                new Button('disabled', 'Disabled', static fn() => $clicks->value++, disabled: true),
            ]),
        );
        $controls = self::root(App::snapshot())['children'];
        self::assertSame(['text' => 'Volume', 'fontSize' => 18.5], $controls[0]['props']);
        self::assertSame(
            ['id' => 'gap', 'type' => 'spacer', 'props' => ['size' => 12], 'children' => []],
            $controls[1],
        );
        self::assertSame(
            [
                'id' => 'slider',
                'type' => 'slider',
                'props' => ['value' => 0.5, 'min' => 0, 'max' => 1, 'step' => 0.25],
                'children' => [],
            ],
            $controls[2],
        );
        self::assertSame(
            [
                'id' => 'progress',
                'type' => 'progress',
                'props' => ['value' => 0.5, 'min' => 0, 'max' => 1],
                'children' => [],
            ],
            $controls[3],
        );
        self::assertSame(['text' => 'Disabled', 'disabled' => true], $controls[4]['props']);
        $controls = self::root(App::dispatch('slider', 'change', 0.75))['children'];
        self::assertSame(0.75, $controls[2]['props']['value']);
        self::assertSame(0.75, $controls[3]['props']['value']);
        self::assertSame(1, self::root(App::dispatch('slider', 'change', 1))['children'][3]['props']['value']);
        App::dispatch('disabled', 'click');
        self::assertSame(0, $clicks->get());
        foreach ([true, '0.5', null, -1, 2, INF, NAN] as $invalid) {
            self::assertThrows(InvalidArgumentException::class, static fn() => App::dispatch(
                'slider',
                'change',
                $invalid,
            ));
        }
        self::assertThrows(InvalidArgumentException::class, static fn() => App::dispatch('slider', 'click', 1));
        self::assertThrows(InvalidArgumentException::class, static fn() => App::dispatch('progress', 'change', 1));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Slider('bad', -1, static fn() => null));
        self::assertThrows(
            InvalidArgumentException::class,
            static fn() => new Slider('bad', 0, static fn() => null, max: 0),
        );
        self::assertThrows(
            InvalidArgumentException::class,
            static fn() => new Slider('bad', 0, static fn() => null, step: 0),
        );
        self::assertThrows(InvalidArgumentException::class, static fn() => new Progress('bad', NAN));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Progress('bad', 101));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Spacer('bad', -1));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Text('bad', 'bad', fontSize: INF));
    }

    public function testNavigator(): void
    {
        $navigator = new Navigator('/');
        self::assertSame('/', $navigator->current());
        self::assertFalse($navigator->canPop());
        $navigator->push('/settings');
        $navigator->push('/profile');
        $navigator->replace('/account');
        self::assertSame('/account', $navigator->current());
        self::assertTrue($navigator->canPop());
        self::assertSame('/settings', $navigator->pop());
        self::assertSame('/', $navigator->pop());
        self::assertSame('/', $navigator->pop());
        self::assertThrows(InvalidArgumentException::class, static fn() => $navigator->push(''));
    }

    public function testSymfonyContainerAutowiring(): void
    {
        $container = App::container();
        self::assertInstanceOf(ContainerBuilder::class, $container);
        $container->register(TestImplementation::class, TestImplementation::class)->setShared(false);
        $container->setAlias(TestService::class, TestImplementation::class)->setPublic(true);
        $container
            ->register(TestConsumer::class, TestConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
            ->setShared(false);
        $container->compile();

        $consumer = App::container()->get(TestConsumer::class);
        self::assertSame(TestImplementation::class, $consumer->service::class);
        self::assertSame(2, $consumer->count);
        self::assertNotSame($consumer->service, App::container()->get(TestConsumer::class)->service);
        self::assertTrue(App::container()->has(TestService::class));
        self::assertThrows(\Psr\Container\NotFoundExceptionInterface::class, static fn() => App::container()->get(
            'missing',
        ));
    }

    public function testApplicationAcceptsAnyPsrContainer(): void
    {
        $navigator = new Navigator('/');
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->once())->method('get')->with(Navigator::class)->willReturn($navigator);
        App::setContainer($container);
        self::assertSame($container, App::container());
        self::assertSame($navigator, App::container()->get(Navigator::class));
    }

    public function testPsrEventDispatcherAndLogger(): void
    {
        $dispatcher = new \League\Event\EventDispatcher();
        $handled = [];
        $dispatcher->subscribeTo(\Surface\UiEvent::class, static function (\Surface\UiEvent $event) use (
            &$handled,
        ): void {
            $handled[] = $event;
        });
        App::setEventDispatcher($dispatcher);
        $handler = new \Monolog\Handler\TestHandler();
        $logger = new \Monolog\Logger('test', [$handler]);
        App::setLogger($logger);
        App::logger()->info('Application ready');
        self::assertTrue($handler->hasInfoThatContains('Application ready'));
        App::run(new Button('action', 'Action', static fn() => null));
        App::dispatch('action', 'click');
        self::assertCount(1, $handled);
        self::assertSame('action', $handled[0]->id);
        self::assertSame('click', $handled[0]->name);
        self::assertNull($handled[0]->value);
    }

    public function testStorage(): void
    {
        $storageRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'surface-sdk-' . bin2hex(random_bytes(8));
        $originalEnvironment = [];
        foreach (['SURFACE_DATA_DIR', 'XDG_DATA_HOME', 'HOME', 'APPDATA'] as $key) {
            $originalEnvironment[$key] = getenv($key);
        }
        $removeTree = static function (string $path) use (&$removeTree): void {
            if (is_dir($path) && !is_link($path)) {
                foreach (scandir($path) as $entry) {
                    if (!($entry !== '.' && $entry !== '..')) {
                        continue;
                    }

                    $removeTree($path . DIRECTORY_SEPARATOR . $entry);
                }
                rmdir($path);
            } elseif (file_exists($path) || is_link($path)) {
                unlink($path);
            }
        };
        try {
            putenv('SURFACE_DATA_DIR=' . $storageRoot . '/app');
            $storage = new Storage('example.app');
            self::assertSame(realpath($storageRoot . '/app'), $storage->directory());
            self::assertFalse($storage->exists('settings/世界.json'));
            self::assertFalse($storage->delete('settings/世界.json'));
            self::assertThrows(RuntimeException::class, static fn() => $storage->read('missing'));
            $settings = ['greeting' => '世界', 'volume' => 1.0, 'enabled' => false];
            $storage->writeJson('settings/世界.json', $settings);
            self::assertSame($settings, new Storage('example.app')->readJson('settings/世界.json'));
            self::assertTrue($storage->exists('settings/世界.json'));
            self::assertThrows(JsonException::class, static fn() => $storage->writeJson('settings/世界.json', INF));
            self::assertSame($settings, $storage->readJson('settings/世界.json'));
            $oldFile = PHP_OS_FAMILY !== 'Windows' ? fopen($storageRoot . '/app/settings/世界.json', mode: 'rb') : null;
            $storage->writeJson('settings/世界.json', ['updated' => true]);
            if (is_resource($oldFile)) {
                self::assertSame($settings, json_decode(
                    stream_get_contents($oldFile),
                    associative: true,
                    flags: JSON_THROW_ON_ERROR,
                ));
                fclose($oldFile);
            }
            self::assertSame(['updated' => true], new Storage()->readJson('settings/世界.json'));
            self::assertSame(['.', '..', '世界.json'], scandir($storageRoot . '/app/settings'));
            $storage->write('empty', '');
            self::assertSame('', $storage->read('empty'));
            $storage->write('broken.json', '{');
            self::assertThrows(JsonException::class, static fn() => $storage->readJson('broken.json'));
            self::assertThrows(RuntimeException::class, static fn() => $storage->write('settings', 'not a directory'));
            self::assertThrows(RuntimeException::class, static fn() => $storage->write('empty/child', 'not a file'));
            self::assertThrows(RuntimeException::class, static fn() => $storage->delete('settings'));
            foreach ([
                '',
                '.',
                '..',
                '../escape',
                'nested/../escape',
                '/absolute',
                'a//b',
                'a/',
                'C:/escape',
                'a\\b',
                "bad\0name",
                'NUL.txt',
            ] as $invalid) {
                self::assertThrows(InvalidArgumentException::class, static fn() => $storage->write($invalid, 'bad'));
                self::assertThrows(InvalidArgumentException::class, static fn() => $storage->read($invalid));
                self::assertThrows(InvalidArgumentException::class, static fn() => $storage->exists($invalid));
                self::assertThrows(InvalidArgumentException::class, static fn() => $storage->delete($invalid));
            }
            self::assertThrows(InvalidArgumentException::class, static fn() => new Storage('../escape'));
            if (PHP_OS_FAMILY !== 'Windows') {
                mkdir($storageRoot . '/outside');
                symlink($storageRoot . '/outside', $storageRoot . '/app/link');
                symlink($storageRoot . '/outside/missing', $storageRoot . '/app/dangling');
                self::assertThrows(RuntimeException::class, static fn() => $storage->write('link/escape', 'bad'));
                self::assertThrows(RuntimeException::class, static fn() => $storage->write('dangling', 'bad'));
                self::assertFalse(file_exists($storageRoot . '/outside/escape'));
            }
            self::assertTrue($storage->delete('settings/世界.json'));
            self::assertFalse($storage->exists('settings/世界.json'));
            putenv('SURFACE_DATA_DIR=relative');
            self::assertThrows(RuntimeException::class, static fn() => new Storage());
            putenv('SURFACE_DATA_DIR=' . $storageRoot . '/app/empty');
            self::assertThrows(RuntimeException::class, static fn() => new Storage());
            putenv('SURFACE_DATA_DIR');
            putenv('XDG_DATA_HOME=' . $storageRoot . '/xdg');
            putenv('HOME=' . $storageRoot . '/home');
            putenv('APPDATA=' . $storageRoot . '/appdata');
            $fallback = match (PHP_OS_FAMILY) {
                'Windows' => $storageRoot . '/appdata',
                'Darwin' => $storageRoot . '/home/Library/Application Support',
                default => $storageRoot . '/xdg',
            };
            $first = new Storage('first');
            $second = new Storage('second');
            self::assertSame(realpath($fallback . '/first'), $first->directory());
            $first->write('private', 'first');
            self::assertFalse($second->exists('private'));
            putenv('XDG_DATA_HOME');
            if (!in_array(PHP_OS_FAMILY, ['Windows', 'Darwin'], strict: true)) {
                $homeStorage = new Storage('home-app');
                self::assertSame(realpath($storageRoot . '/home/.local/share/home-app'), $homeStorage->directory());
            }
            putenv('HOME');
            putenv('APPDATA');
            self::assertThrows(RuntimeException::class, static fn() => new Storage());
        } finally {
            foreach ($originalEnvironment as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            $removeTree($storageRoot);
        }
    }

    public function testDataAttributes(): void
    {
        $metadata = [
            'state' => 'open',
            'selected' => true,
            'disabled' => false,
            'level' => 2,
            'empty' => '',
            'missing' => null,
        ];
        $normalized = ['state' => 'open', 'selected' => 'true', 'disabled' => 'false', 'level' => '2', 'empty' => ''];
        foreach ([
            new Column('column', data: $metadata),
            new Row('row', data: $metadata),
            new Text('text', 'Text', data: $metadata),
            new Button('button', 'Button', static fn() => null, data: $metadata),
            new Input('input', '', static fn() => null, data: $metadata),
            new Checkbox('checkbox', 'Checkbox', false, static fn() => null, data: $metadata),
            new Slider('slider', 0, static fn() => null, data: $metadata),
            new Progress('progress', 0, data: $metadata),
            new Icon('icon', 'M 0 0 L 24 24', data: $metadata),
            new Image('image', 'photo.png', data: $metadata),
            new Spacer('spacer', data: $metadata),
        ] as $node) {
            self::assertSame($normalized, $node->data);
            App::run($node);
            self::assertSame($normalized, self::root(App::snapshot())['data']);
        }
        foreach ([['Invalid' => 'value'], ['state' => []], ['state' => INF], [0 => 'value']] as $invalid) {
            self::assertThrows(
                InvalidArgumentException::class,
                static fn() => new Text('bad-data', 'Bad data', data: $invalid),
            );
        }
        $open = new Signal(false);
        App::run(
            static fn() => new Button('metadata-toggle', 'Toggle', static fn() => $open->set(!$open->get()), data: [
                'state' => $open->get() ? 'open' : 'closed',
                'selected' => $open->get() ? '' : null,
            ]),
        );
        self::assertSame(['state' => 'closed'], self::root(App::snapshot())['data']);
        self::assertSame(
            ['state' => 'open', 'selected' => ''],
            self::root(App::dispatch('metadata-toggle', 'click'))['data'],
        );
        self::assertSame(['state' => 'closed'], self::root(App::dispatch('metadata-toggle', 'click'))['data']);
    }

    public function testTailwindAndMedia(): void
    {
        // `class` is a standard Node property passed straight to NSH Tailwind resolution; no style-resolver layer.
        $styled = new Text('styled', 'Hello', class: 'text-lg font-bold');
        App::run($styled);
        self::assertSame(['text' => 'Hello', 'class' => 'text-lg font-bold'], self::root(App::snapshot())['props']);
        App::run(new Text('plain', 'Hello'));
        self::assertSame(['text' => 'Hello'], self::root(App::snapshot())['props']);

        App::run(new Column('media', [
            new Icon('icon', 'M 0 0 L 24 24', size: 32),
            new Image('image', 'assets/photo.png'),
        ]));
        $media = self::root(App::snapshot())['children'];
        self::assertSame('icon', $media[0]['type']);
        self::assertSame(['path' => 'M 0 0 L 24 24', 'size' => 32, 'viewBox' => 24], $media[0]['props']);
        self::assertSame('image', $media[1]['type']);
        self::assertSame(['path' => 'assets/photo.png'], $media[1]['props']);
        self::assertThrows(InvalidArgumentException::class, static fn() => new Icon('icon', '', size: 32));
        self::assertThrows(InvalidArgumentException::class, static fn() => new Image('image', "\0"));
    }

    public function testApplicationColorScheme(): void
    {
        // Application color scheme is set directly, no style-resolver layer.
        $scheme = new Signal('light');
        App::colorScheme('light');
        App::run(new Button('scheme-toggle', 'Toggle scheme', static function () use ($scheme): void {
            $scheme->set($scheme->get() === 'light' ? 'dark' : 'light');
            App::colorScheme($scheme->get());
        }));
        self::assertSame('light', json_decode(App::snapshot(), associative: true)['colorScheme']);
        self::assertSame(
            'dark',
            json_decode(App::dispatch('scheme-toggle', 'click'), associative: true)['colorScheme'],
        );
        self::assertSame(
            'light',
            json_decode(App::dispatch('scheme-toggle', 'click'), associative: true)['colorScheme'],
        );
        self::assertThrows(InvalidArgumentException::class, static fn() => App::colorScheme('invalid'));
        // `null` restores the runtime default (no `colorScheme` field emitted).
        App::colorScheme(null);
        App::run(new Text('plain-scheme', 'x'));
        self::assertFalse(array_key_exists('colorScheme', json_decode(App::snapshot(), associative: true)));
    }
}
