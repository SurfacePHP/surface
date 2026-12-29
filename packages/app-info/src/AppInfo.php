<?php

declare(strict_types=1);

namespace Surface\AppInfo;

use Closure;
use stdClass;
use Surface\Nsh;

final readonly class AppInfo
{
    private function __construct(
        public ?string $id,
        public ?string $name,
        public ?string $version,
        public ?int $build,
        public bool $development,
    ) {}

    /** @param Closure(?AppInfo, ?string): void $then */
    public static function current(Closure $then): string
    {
        return Nsh::call('App.info', [], static function (mixed $value, ?string $error) use ($then): void {
            if ($error !== null || $value === null) {
                $then(null, $error);
                return;
            }

            $info = self::decode($value);
            $then($info, $info === null ? 'Invalid App.info response.' : null);
        });
    }

    /** @param Closure(?string, ?string): void $then */
    public static function dataDirectory(Closure $then): string
    {
        return Nsh::call('App.dataDirectory', [], static function (mixed $value, ?string $error) use ($then): void {
            if ($error !== null || $value === null) {
                $then(null, $error);
            } elseif (!is_string($value) || trim($value) === '' || str_contains($value, "\0")) {
                $then(null, 'Invalid App.dataDirectory response.');
            } else {
                $then($value, null);
            }
        });
    }

    public function displayName(): ?string
    {
        return $this->name ?? $this->id;
    }

    public function versionLabel(): ?string
    {
        if ($this->build === null) {
            return $this->version;
        }
        return $this->version === null ? "Build {$this->build}" : "{$this->version} ({$this->build})";
    }

    private static function decode(mixed $value): ?self
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (!is_array($value) || !is_bool($value['development'] ?? null)) {
            return null;
        }

        $build = $value['build'] ?? null;
        if ($build !== null && (!is_int($build) || $build < 0)) {
            return null;
        }
        foreach (['id', 'name', 'version'] as $key) {
            $text = $value[$key] ?? null;
            if ($text !== null && (!is_string($text) || str_contains($text, "\0"))) {
                return null;
            }
            $value[$key] = $text === null || trim($text) === '' ? null : $text;
        }

        return new self($value['id'], $value['name'], $value['version'], $build, $value['development']);
    }
}
