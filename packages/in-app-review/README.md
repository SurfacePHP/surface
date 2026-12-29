# surfacephp/in-app-review

Run `surface plugin add in-app-review` with the candidate catalog and rebuild
for Android or iOS. Android uses Play In-App Review 2.0.2 via Maven and needs
Gradle 8.14.5 and JDK 17 or 21. iOS uses StoreKit.

```php
use Surface\InAppReview\InAppReview;

// After a completed task at a natural stopping point:
InAppReview::request()->then(
    static fn(string $result) => print($result),
    static fn(Throwable $e) => error_log($e->getMessage()),
);
```

`backend()` returns `google-play` or `storekit`. `requested` confirms a
request only. Store quotas, signing, installation source and account settings
control visibility. The API cannot determine whether a user rated the app.
Avoid repeated prompts, filtering users by sentiment or rewarding reviews.
Handle `busy`, `unavailable` and Android `timeout`.

For a separate user-initiated store link, call `openStore('123456789')` with
your numeric App Store ID. Android ignores that parameter and opens the
installed package's Play listing. Never automatically open the listing when
a prompt finishes.

`php packages/in-app-review/tests/api.php` uses simulated callbacks. Mobile
probes only inspect the backend. They never request a rating or open a store.
