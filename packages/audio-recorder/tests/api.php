<?php

declare(strict_types=1);

use Surface\AudioRecorder\AudioRecorder as Audio;

require dirname(__DIR__, 2) . '/native-test.php';
require dirname(__DIR__) . '/src/AudioRecorder.php';

probe('audio_recorder', 'status', [], Audio::status(...), ['state' => 'idle', 'granted' => false]);
probe('audio_recorder', 'permission', [], Audio::requestPermission(...), false);
probe('audio_recorder', 'start', [], Audio::start(...), null, 'denied');
probe('audio_recorder', 'permission', [], Audio::requestPermission(...), true);
probe('audio_recorder', 'start', [], Audio::start(...), true);
probe('audio_recorder', 'start', [], Audio::start(...), null, 'busy');
probe('audio_recorder', 'pause', [], Audio::pause(...), true);
probe('audio_recorder', 'resume', [], Audio::resume(...), true);
probe('audio_recorder', 'stop', [], Audio::stop(...), '/private/note.m4a');
probe('audio_recorder', 'cancel', [], Audio::cancel(...), false);
probe('audio_recorder', 'stop', [], Audio::stop(...), null, 'invalid-state');
echo "Recorder: simulated permission, denial, retry, pause, resume, stop and cancellation passed\n";
