<?php

declare(strict_types=1);

require getenv('SURFACE_AUTOLOAD') ?: dirname(__DIR__, 2).'/autoload.php';

use Surface\{App, Column, Nsh, Signal, Text};

$shortcut = new Signal('');

App::run(fn () => new Column('root', [
    new Text('title', 'New tab shortcut', class: 'text-xl font-semibold'),
    new Nsh('recorder', 'ShortcutInput',
        attributes: ['placeholder' => 'Record shortcut', 'accessibilityLabel' => 'New tab shortcut'],
        class: 'h-12 rounded-md border border-gray-500 px-3 focus:border-blue-500',
        handlers: ['change' => fn ($event) => $shortcut->set($event['value'])],
    ),
    new Text('current', $shortcut->get() === '' ? 'Unassigned' : 'Recorded: '.$shortcut->get()),
    new Text('help', 'Focus the field and press a shortcut. Backspace clears it. Escape stops recording.'),
], class: 'gap-3 p-6'), 'Surface Shortcuts', 560, 270);
