<?php

declare(strict_types=1);

require_once __DIR__ . '/ocr.php';

define('SDK', realpath(getenv('SURFACE_SDK') ?: ROOT . '/dist/surface-sdk-release/surface'));

final class TestDisplay
{
    public string $dir;
    public string $artifacts;
    public array $env;
    private string $probe;
    private $server;
    private $app;
    private string $id = '';

    public function __construct(string $artifacts)
    {
        directory($artifacts);
        $this->artifacts = realpath($artifacts);
        $this->dir = $temp = temporary(sys_get_temp_dir(), 'surface-display-');
        register_shutdown_function(function () {
            $this->stop();
            if ($this->server) {
                stopTest($this->server);
            }
            removeTree($this->dir);
        });
        $bin = getenv('SURFACE_RELOAD_ONLY') === '1' ? SDK : (getenv('SURFACE_RUNTIME') ?: SDK);
        $catalog = json_decode(output([$bin, '--nsh-api']), flags: JSON_THROW_ON_ERROR);
        ensure(
            !array_diff(['NavStack', 'NavPage', 'Dialog', 'List'], array_column($catalog->components, 'name')),
            'Expected NSH 0.9',
        );
        $target = __DIR__ . '/x11/target';
        run(['cargo', 'build', '--locked', '--manifest-path', __DIR__ . '/x11/Cargo.toml', '--target-dir', $target]);
        $this->probe = "$target/debug/surface-x11-probe";
        $lock = fopen(sys_get_temp_dir() . '/surface-xwayland-' . posix_getuid() . '.lock', 'c');
        ensure(flock($lock, LOCK_EX), 'Cannot reserve display');
        $number = array_find(
            range(90, 109),
            fn($n) => !file_exists("/tmp/.X11-unix/X$n") && !file_exists("/tmp/.X$n-lock"),
        );
        ensure($number !== null, 'No free Xwayland display');
        $display = ":$number";
        $auth = "$temp/Xauthority";
        touch($auth);
        chmod($auth, 0600);
        run(['xauth', '-f', $auth, 'add', $display, '.', bin2hex(random_bytes(16))]);
        $this->env =
            [
                'DISPLAY' => $display,
                'SURFACE_TEST_DISPLAY' => $display,
                'XAUTHORITY' => $auth,
                'GDK_BACKEND' => 'x11',
                'XDG_CACHE_HOME' => "$temp/cache",
                'XDG_DATA_HOME' => "$temp/data",
            ] + getenv();
        $log = fopen("$artifacts/xwayland.log", 'w');
        $xvfb = getenv('SURFACE_TEST_XVFB');
        $server = $xvfb
            ? [$xvfb, $display, '-screen', '0', '1024x768x24']
            : ['Xwayland', $display, '-geometry', '1024x768'];
        $this->server = proc_open(
            [...$server, '-auth', $auth, '-nolisten', 'tcp', '-noreset'],
            [STDIN, $log, $log],
            $pipes,
        );
        until(fn() => file_exists("/tmp/.X11-unix/X$number"), 'Private X11 server', 8);
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    public function stop(): void
    {
        if ($this->app) {
            stopTest($this->app);
            $this->app = null;
        }
    }

    public function start(array $command, ?string $title, string $name = 'app', array $size = []): void
    {
        $this->stop();
        $log = fopen("$this->artifacts/$name.log", 'a');
        $this->app = proc_open($command, [STDIN, $log, $log], $pipes, null, $this->env);
        if ($title !== null) {
            $this->focus($title, $size);
        }
    }

    public function pid(): int
    {
        $status = proc_get_status($this->app);
        ensure($status['running'], 'Test application is not running');
        return $status['pid'];
    }

    public function waitForWindow(string $title): void
    {
        until(
            function () use ($title) {
                $this->pid();
                return trim(output([$this->probe, 'find', $title], env: $this->env));
            },
            "Window $title",
            20,
            10_000,
        );
    }

    public function focus(string $title, array $size = []): void
    {
        $this->id = until(
            function () use ($title) {
                ensure(proc_get_status($this->app)['running'], "Application exited: $title");
                return trim(output([$this->probe, 'find', $title], env: $this->env));
            },
            "Window $title",
            30,
        );
        // GTK may still be centering the newly mapped window.
        usleep(500000);
        $this->command('focus', ...$size);
        usleep(250000);
    }

    public function command(string $action, mixed ...$args): string
    {
        return output([$this->probe, $action, $this->id, ...array_map(strval(...), $args)], env: $this->env);
    }

    /** Focus a native dialog parented to the current application window. */
    public function focusDialog(): void
    {
        $this->id = until(fn() => trim($this->command('dialog')), 'Native dialog', 8);
        usleep(500000);
        $this->command('focus');
        usleep(250000);
    }

    public function close(): void
    {
        $this->command('close');
        until(fn() => !proc_get_status($this->app)['running'], 'Window close', 10);
        $code = proc_close($this->app);
        $this->app = null;
        ensure($code === 0, "Application exited with $code");
    }

    public function shot(string $name): string
    {
        $path = "$this->artifacts/$name.png";
        file_put_contents("$this->dir/screen.ppm", $this->command('shot'));
        run(['magick', "$this->dir/screen.ppm", $path]);
        return $path;
    }

    public function rows(string $name): array
    {
        $image = $this->shot($name);
        $target = "$this->dir/ocr.png";
        run(['magick', $image, '-colorspace', 'gray', '-threshold', '65%', '-negate', '-resize', '200%', $target]);
        $rows = words($target);
        foreach ($rows as &$row) {
            foreach (['x', 'y', 'width', 'height'] as $field) {
                $row[$field] = intdiv($row[$field], 2);
            }
        }
        return $rows;
    }

    /** Isolate bright lettering on colored controls in a light window. */
    public function lightText(string $name): array
    {
        $target = "$this->dir/letters.png";
        run([
            'magick',
            "$this->artifacts/$name.png",
            '-colorspace',
            'gray',
            '-morphology',
            'TopHat',
            'Disk:3',
            '-negate',
            '-resize',
            '300%',
            $target,
        ]);
        $rows = words($target);
        foreach ($rows as &$row) {
            foreach (['x', 'y', 'width', 'height'] as $field) {
                $row[$field] = intdiv($row[$field], 3);
            }
        }
        return $rows;
    }

    public function visible(string $name, string $text, string ...$also): string
    {
        // Keep all observations on one frame. A dark heading and a light
        // button may require different filters on the same screenshot.
        $matches = static fn(array $readings): bool => (
            array_any(
                $readings,
                static fn(string $actual) => (
                    stripos(str_replace(' ', '', $actual), str_replace(' ', '', $text)) !== false
                ),
            )
            && array_all($also, static fn(
                string $extra,
            ) => array_any($readings, static fn(string $actual) => str_contains($actual, $extra)))
        );
        $first = true;
        return until(
            function () use ($name, $matches, &$first) {
                $readings = [textOf($this->rows($name))];
                // A click can return before WebKit paints the new page. Get
                // a fresh frame before spending the timeout filtering the old one.
                if ($first && !$matches($readings)) {
                    $first = false;
                    return null;
                }
                if (!$matches($readings)) {
                    // A hard threshold clips the stems on small antialiased labels.
                    $target = "$this->dir/ocr-gray.png";
                    run(['magick', "$this->artifacts/$name.png", '-resize', '300%', '-negate', $target]);
                    $readings[] = textOf(words($target, 6));
                }
                if (!$matches($readings)) {
                    $readings[] = textOf($this->lightText($name));
                }
                return $matches($readings) ? implode("\n", $readings) : null;
            },
            'Missing ' . implode(', ', [$text, ...$also]),
            15,
        );
    }

    public function point(string $text): array
    {
        return until(
            function () use ($text) {
                $point = position($this->rows('action'), $text);
                if ($point) {
                    return $point;
                }
                // Input placeholders use a muted foreground color.
                $target = "$this->dir/muted.png";
                run([
                    'magick',
                    "$this->artifacts/action.png",
                    '-resize',
                    '200%',
                    '-colorspace',
                    'gray',
                    '-threshold',
                    '33%',
                    '-negate',
                    $target,
                ]);
                $point = position(words($target), $text);
                return (
                    $point ? [intdiv($point[0], 2), intdiv($point[1], 2)] : position($this->lightText('action'), $text)
                );
            },
            "Control $text",
            10,
        );
    }

    public function press(string $text, int $dx = 0, int $dy = 0): void
    {
        [$x, $y] = $this->point($text);
        $this->command('click', $x + $dx, $y + $dy);
    }

    public function type(string $text): void
    {
        usleep(250000);
        $this->command('type', $text);
    }
}
