<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
ensure(getenv('SURFACE_ANDROID_EPHEMERAL') === '1' && getenv('ANDROID_SERIAL') === 'emulator-5560', 'Use suite mode');
androidArgs('dev.surfacephp.external', 'external');
launch();
waitText('External plugin', 'initial');
tapNode(appButton('Send ping'));
waitText('Pong 1', 'pong');
tapNode(appButton('Unknown method'));
waitText('Unknown operation rejected', 'rejected');
tapNode(appButton('Send ping'));
waitText('Pong 2', 'repeated');
echo "Third-party PHP to Android ping, rejection and retry passed\n";
