<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Text to Speech" width="100%"></a>
</p>

<p align="center"><strong>Read text aloud with the device’s installed voices.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/text-to-speech"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/text-to-speech?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/TextToSpeech.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

From a local 1.0.0-rc.1 project run `surface plugin add text-to-speech`.
For Composer projects:

```sh
composer require surfacephp/text-to-speech
```

Rebuild your Android app (API 33+).

The iOS development backend uses AVSpeechSynthesizer. Voice availability
depends on installed languages; rates are clamped to the system range.
Use a language tag such as `en-US` or pass `''` for the default voice.
Start speech in the foreground. Queued speech stops on backgrounding and
termination. A rejected voice or invalid request leaves the current
utterance alone. The SDK's `tests/apple-callbacks.php --package text-to-speech`
verifies the queue and interruption with a silent provider.

## Usage

Queue an English announcement at the default speed:

```php
use Surface\TextToSpeech\TextToSpeech;

TextToSpeech::speak('Your order is ready.', language: 'en-US')->then(
    static fn (bool $queued) => print $queued ? 'Queued' : 'Unavailable',
    static fn (Throwable $e) => error_log('Speech engine unavailable'),
);
```

<details>
<summary>API notes and limitations</summary>

System speech synthesis. speak accepts a BCP 47 locale and speed and returns true when queued. A new utterance replaces the previous one. Audio stops when the activity stops. Requires an installed TTS engine.

On Android use an installed voice, for example `en-US`. Initialization
times out after 15 seconds. A missing language, engine error or interrupted
initialization rejects the request. Stop and shutdown also run during host
destruction. `tests/android-actions.php` uses a silent test engine to
exercise the queue, cancellation and restart without producing audio.

- `TextToSpeech::speak(string $text, string $language = '', float $rate = 1.0)`
- `TextToSpeech::stop()`
- `TextToSpeech::isSpeaking()`

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)


## Desktop support

Linux uses `espeak-ng`; macOS uses `say`; Windows uses System.Speech via
Windows PowerShell. Install the requested voice first. `speak()` acknowledges
launch. `isSpeaking()` reports active playback or rejects the request after an
engine failure. `stop()` interrupts the current utterance and can be repeated.
Desktop text is limited to 16 KiB, rate to 0.1–4, and a language tag to 47 ASCII
letters, digits and hyphens. Invalid arguments leave active speech intact.

Migration to 1.0.0-rc.1: rebuild the app with the new host to stop the engine
on normal exit. Call `stop()` when leaving a view or cancelling a task. On
Linux the helper also exits if its parent dies. The SDK's `tests/linux-actions.php`
checks interruption, replacement, error and retry with a silent test process.
