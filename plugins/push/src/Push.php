<?php

declare(strict_types=1);

namespace Surface\Push;

use Closure;
use InvalidArgumentException;
use Surface\Nsh;

final class Push
{
    public static function available(Closure $then): string
    {
        return Nsh::call('Push.available', then: $then);
    }

    public static function register(Closure $then): string
    {
        return Nsh::call('Push.register', then: $then);
    }

    public static function token(Closure $then): string
    {
        return Nsh::call('Push.token', then: $then);
    }

    public static function nextEvent(Closure $then): string
    {
        return Nsh::call('Push.nextEvent', then: $then);
    }

    public static function presentation(Closure $then, ?string $thread = null): string
    {
        return (
            $thread === null
                ? Nsh::call('Push.getForegroundPresentation', then: $then)
                : Nsh::call('Push.getThreadPresentation', [$thread], $then)
        );
    }

    public static function setPresentation(
        bool $banner,
        bool $list,
        bool $sound,
        bool $badge,
        ?string $thread = null,
        ?Closure $then = null,
    ): string {
        $options = compact('banner', 'list', 'sound', 'badge');
        return (
            $thread === null
                ? Nsh::call('Push.setForegroundPresentation', [$options], $then)
                : Nsh::call('Push.setThreadPresentation', [$thread, $options], $then)
        );
    }

    public static function resetThread(string $thread, ?Closure $then = null): string
    {
        return Nsh::call('Push.setThreadPresentation', [$thread, null], $then);
    }

    public static function closeThread(string $thread, ?Closure $then = null): string
    {
        return Nsh::call('Push.closeThread', [$thread], $then);
    }

    public static function completeBackground(string $id, string $result = 'noData', ?Closure $then = null): string
    {
        if (!in_array($result, ['newData', 'noData', 'failed'], strict: true)) {
            throw new InvalidArgumentException('Expected newData, noData or failed.');
        }
        return Nsh::call('Push.completeBackground', [$id, $result], $then);
    }
}
