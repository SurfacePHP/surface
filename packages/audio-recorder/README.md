# surfacephp/audio-recorder

Install with `surface plugin add audio-recorder` from the candidate catalog and
rebuild your Android or iOS app. Microphone recording is foreground-only.
Use a visible recording indicator and a Stop button. Ask for permission on an
explicit user action. Start only after the user agrees.

```php
use Surface\AudioRecorder\AudioRecorder;

$fail = static fn(Throwable $e) => error_log($e->getMessage());
// In the permission button handler:
AudioRecorder::requestPermission()->then(
    static fn(bool $allowed) => print($allowed ? 'Ready' : 'Microphone denied'), $fail
);
// In separate handlers, after the previous operation completes:
$record = static fn() => AudioRecorder::start()->then(static fn() => print('Recording'), $fail);
$stop = static fn() => AudioRecorder::stop()->then(static fn(string $path) => print($path), $fail);
```

`status()` returns `state` (`idle`, `recording`, `paused`) and `granted`.
`start()` never requests permission implicitly. `pause()` and `resume()` keep
the current file. `stop()` finalizes a mono AAC M4A under the app's data
directory; the caller owns the file. Very short recordings may fail to
finalize. `cancel()` discards the active recording and returns whether one
existed. Leaving the foreground discards unfinished recordings; query status
on return. Only one recording is supported. Do not share the iOS audio session
with a second audio controller while recording.

Android declares RECORD_AUDIO. On iOS set `SURFACE_APPLE_NSMicrophoneUsageDescription`
at build time to explain every use, including speech recognition if installed.
Handle `denied`, `inactive`, `busy`, `invalid-state` and `unavailable`.
The SDK can throw on dispatch or reject the asynchronous request.

`php packages/audio-recorder/tests/api.php` exercises simulated responses.
The mobile probe checks idle status and an invalid pause without recording.
