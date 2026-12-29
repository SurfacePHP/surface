<?php

declare(strict_types=1);

namespace Surface\FeatureFlags;

use InvalidArgumentException;

final class FeatureFlags
{
    /** Rules are rollout percentages plus explicit overrides for individual audiences. */
    public function __construct(private readonly array $rollouts, private readonly array $overrides = [])
    {
        foreach ($rollouts as $name => $percent) {
            if (!is_string($name) || $name === '' || !is_int($percent) || $percent < 0 || $percent > 100) {
                throw new InvalidArgumentException('Expected flag names and integer percentages');
            }
        }
        foreach ($overrides as $settings) {
            if (!is_array($settings) || array_diff_key($settings, $rollouts)
                || !array_all($settings, static fn($value) => is_bool($value))) {
                throw new InvalidArgumentException('Unknown or non-boolean override');
            }
        }
    }

    public function enabled(string $name, string $subject): bool
    {
        if (!isset($this->rollouts[$name])) {
            return false;
        }
        $bucket = hexdec(substr(hash('sha256', strlen($name) . ":$name$subject"), 0, 7)) % 100;
        return $this->overrides[$subject][$name] ?? ($bucket < $this->rollouts[$name]);
    }

    public function snapshot(string $subject): array
    {
        $result = [];
        foreach ($this->rollouts as $name => $_) {
            $result[$name] = $this->enabled($name, $subject);
        }
        return $result;
    }
}
