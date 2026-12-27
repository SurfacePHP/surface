# surfacephp/url-launcher

Use inside a user action in a SurfacePHP native app. Install from a Composer
path repository. `Linking.openURL` is part of the SDK's NSH backend.

```php
use Surface\UrlLauncher\UrlLauncher;

UrlLauncher::web('https://example.org/help', static function (?bool $opened, ?string $error): void {
    if (!$opened) {
        echo $error ?? 'No handler accepted the link.';
    }
});
```

`email($address, $subject, $body)`, `phone($number)` and `sms($number)`
accept an optional final `then` callback. They request the system handler;
the result does not confirm message delivery or call completion. No direct
call or send permissions are requested. Handler availability and allowed
schemes depend on the host. Use international digits with optional leading
`+`. Pass raw text for email fields and a complete encoded URL for `web`.
Rejects invalid input before dispatch. Applications opening user-supplied
links should also check destinations against their own trusted hosts.

`php packages/url-launcher/tests/api.php` exercises dispatch without opening apps.
