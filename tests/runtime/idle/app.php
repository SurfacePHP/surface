<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/autoload.php';

use Surface\App;
use Surface\Button;
use Surface\Column;
use Surface\NativeRequest;
use Surface\Nsh;
use Surface\Signal;
use Surface\Text;

$count = new Signal(0, key: false);
$rows = [];
for ($i = 0; $i < 5000; ++$i) {
    $rows[] = new Text("item-$i", "Record $i", fontSize: 16, class: 'h-6');
}
$callback = Nsh::callback(fn() => $count->value++);
App::run(
    fn() => new Column('main', [
        new Text('count', "Count: {$count->value}", data: ['callback' => $callback['$nshCallback']]),
        new Button('increment', 'Increment', fn() => $count->value++),
        new Button('release', 'Release', fn() => Nsh::releaseCallback($callback)),
        new Button('schedule', 'Schedule', fn() => NativeRequest::completed('idle', 'test', 1)->then(
            fn(int $delta) => $count->value += $delta,
        )),
        ...$rows,
    ]),
);
