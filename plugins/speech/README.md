<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Speech Recognition" width="100%"></a>
</p>

<p align="center"><strong>Transcribe speech with the device’s recognition service.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/speech"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/speech?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Speech.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the local 1.0.0-rc.1 kit run `surface plugin add speech` in your app.
For a Composer installation:

```sh
composer require surfacephp/speech
```

Rebuild with the `speech` feature. On Android request microphone permission
before listening and check for an installed speech service. On Apple platforms
configure speech recognition and microphone usage descriptions. Availability
and interim results depend on the system provider. Always call `available()`
and handle a denied permission or unavailable service.

On Linux install FFmpeg with PulseAudio input and whisper.cpp's `whisper-cli`
in absolute `PATH` directories. Set `SURFACE_WHISPER_MODEL` to an absolute,
readable model file. The Linux backend checks both executables before capture.
Ask for consent before recording: there is no system permission dialog. One session
records up to 30 seconds and emits final text only. Call stop to transcribe early,
abort to discard, and consume next through the end event. Audio and text are
temporary local files in a private directory. Normal window close stops the
helper and removes this directory. Forced termination stops the helper but can
leave temporary files. On Windows, handle an unavailable system service.

## Usage

After microphone access is granted, start a session and consume its events:

```php
use Surface\Speech\Speech;

function listen(string $session): void
{
    Speech::next($session, static function ($event, ?string $error) use ($session): void {
        if ($error !== null || $event === null || $event['type'] === 'end') {
            echo $error ?? $event['error'] ?? 'Finished';
            return;
        }
        if ($event['type'] === 'result') {
            echo $event['text'];
        }
        listen($session);
    });
}

Speech::recognize(static function ($session, ?string $error): void {
    if ($error !== null) {
        echo $error;
        return;
    }
    listen($session);
}, language: 'en-US');
```

<details>
<summary>API notes and limitations</summary>

The callback receives a session ID. Read events with next until end. stop requests a final result; abort discards the session. Requires microphone access.

Asynchronous calls return a request ID. The callback receives the result and a nullable error string.
Keep one pending `next()` per session. To retry after an error or abort,
start another session. During migration to 1.0.0-rc.1 keep the existing PHP
signatures and handle a failed `recognize()` callback before using its ID.
The SDK's `tests/linux-speech.php` exercises cancellation, retry and shutdown
against inert helper programs without accessing a microphone.

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
