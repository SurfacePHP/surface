<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';

const OBJC_SOURCES = [
    'libobjc2-v2.3' => [
        'https://codeload.github.com/gnustep/libobjc2/tar.gz/refs/tags/v2.3',
        '5ead2276b42a534ac40437ce53b2231320b985539dc325453d93874be8d92869',
    ],
    'robin-map-v1.4.1' => [
        'https://codeload.github.com/Tessil/robin-map/tar.gz/refs/tags/v1.4.1',
        '0e3f53a377fdcdc5f9fed7a4c0d4f99e82bbb64175233bd13427fef9a771f4a1',
    ],
    'gnustep-make-2.9.4' => [
        'https://github.com/gnustep/tools-make/releases/download/make-2_9_4/gnustep-make-2.9.4.tar.gz',
        'b956b89d1c1f7aac57da8a20058058b112ed8cf929807ea9f71a47163010e5dd',
    ],
    'gnustep-base-1.32.0' => [
        'https://github.com/gnustep/libs-base/releases/download/base-1_32_0/gnustep-base-1.32.0.tar.gz',
        '65222e80a9f2afec40da2f1080f0c66a65a065706398ad6d87a0f7c127ca629e',
    ],
];

function objcFetch(string $cache, string $name, bool $download): string
{
    [$url, $digest] = OBJC_SOURCES[$name];
    $path = "$cache/$name.tar.gz";
    if ($download && !file_exists($path) && !is_link($path)) {
        $tmp = temporary($cache, '.fetch-');
        try {
            testProcess([
                'curl',
                '-q',
                '--proto',
                '=https',
                '--proto-redir',
                '=https',
                '-fsSL',
                '--max-time',
                '90',
                '--max-filesize',
                '8388608',
                '--limit-rate',
                '3M',
                '-o',
                "$tmp/source",
                $url,
            ], 95);
            ensure(hash_file('sha256', "$tmp/source") === $digest, "Unexpected SHA-256 for $url");
            ensure(link("$tmp/source", $path), 'Cannot save source archive');
        } finally {
            removeTree($tmp);
        }
    }
    ensure(
        is_file($path) && !is_link($path) && hash_file('sha256', $path) === $digest,
        "Provide $path ($digest) or use --download with an empty cache",
    );
    echo "$url $digest\n";
    return $path;
}

function objcMocks(string $work, string $cache, bool $download, int $jobs): void
{
    $prefix = "$work/prefix";
    mkdir("$work/home", 0700);
    $env = [
        'HOME' => "$work/home",
        'TMPDIR' => $work,
        'PATH' => "$prefix/bin:" . getenv('PATH'),
        'LANG' => 'C.UTF-8',
        'CC' => 'clang',
        'CXX' => 'clang++',
        'OBJC' => 'clang',
        'OBJCXX' => 'clang++',
    ];
    $run = static function (string $cwd, string ...$cmd) use ($work, &$env): string {
        echo "$cwd ", implode(' ', $cmd), "\n";
        return trim(testProcess($cmd, 900, "$work/$cwd", $env)[1]);
    };
    foreach (array_keys(OBJC_SOURCES) as $name) {
        $tar = objcFetch($cache, $name, $download);
        $run(
            '.',
            'tar',
            '--no-same-owner',
            '--no-same-permissions',
            '--exclude=*.py',
            '--exclude=*.pyc',
            '--exclude=__pycache__',
            '-xzf',
            $tar,
        );
    }
    $run(
        '.',
        'cmake',
        '-S',
        'libobjc2-2.3',
        '-B',
        'build',
        '-DCMAKE_BUILD_TYPE=Release',
        "-DCMAKE_INSTALL_PREFIX=$prefix",
        '-DGNUSTEP_INSTALL_TYPE=NONE',
        '-DTESTS=OFF',
        '-DFETCHCONTENT_FULLY_DISCONNECTED=ON',
        "-DFETCHCONTENT_SOURCE_DIR_ROBINMAP=$work/robin-map-1.4.1",
    );
    $run('.', 'cmake', '--build', 'build', '--target', 'install', '-j', (string) $jobs);
    $linker = testProcess(['sh', '-c', 'command -v ld.lld'], 5, env: $env, check: false)[0] === 0 ? 'lld' : 'gold';
    $env += [
        'LD_LIBRARY_PATH' => "$prefix/lib",
        'PKG_CONFIG_PATH' => "$prefix/lib/pkgconfig",
        'CPPFLAGS' => "-I$prefix/include",
        'LDFLAGS' => "-fuse-ld=$linker -L$prefix/lib -Wl,-rpath,$prefix/lib",
    ];
    $make = 'gnustep-make-2.9.4';
    $run(
        $make,
        './configure',
        "--prefix=$prefix",
        '--with-layout=fhs',
        '--disable-importing-config-file',
        "--with-config-file=$prefix/etc/GNUstep.conf",
        '--with-library-combo=ng-gnu-gnu',
        '--enable-objc-arc',
        '--with-runtime-abi=gnustep-2.0',
    );
    $run($make, 'make', 'install');
    $env += [
        'GNUSTEP_MAKEFILES' => "$prefix/share/GNUstep/Makefiles",
        'GNUSTEP_CONFIG_FILE' => "$prefix/etc/GNUstep.conf",
    ];
    foreach (['LOCAL', 'SYSTEM'] as $domain) {
        foreach (['LIBRARIES', 'HEADERS', 'TOOLS', 'LIBRARY'] as $kind) {
            $path = $run('.', "$prefix/bin/gnustep-config", "--variable=GNUSTEP_{$domain}_$kind");
            $resolved = $run('.', 'realpath', '-m', '--', $path);
            ensure(
                $path !== '' && str_starts_with("$resolved/", "$prefix/"),
                "Unexpected GNUstep $domain $kind: $path",
            );
        }
    }
    $base = 'gnustep-base-1.32.0';
    // The configure ABI probe deliberately assigns an NSString literal to FooConstantString.
    $env['CFLAGS'] = '-O2 -Wno-error=incompatible-pointer-types';
    $run($base, './configure', "--prefix=$prefix", '--disable-libdispatch');
    unset($env['CFLAGS']);
    $run($base, 'make', "-j$jobs");
    $run($base, 'make', 'install');
    echo "Objective-C test prefix: $prefix\n";
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    foreach ($argv as $i => $arg) {
        if ($arg === '-j') {
            $argv[$i] = '--jobs';
        }
    }
    $args = options(['cache', 'jobs'], ['download']);
    $jobs = $args['jobs'] ?? '1';
    ensure((bool) preg_match('/^[1-8]$/D', $jobs), 'Expected -j 1 through 8');
    $path = $args[0];
    ensure(
        preg_match('~^[/A-Za-z0-9._-]+$~D', $path) && !file_exists($path) && !is_link($path),
        'Expected a fresh build directory',
    );
    $work = trim(testProcess(['realpath', '-m', '--', $path], 5)[1]);
    ensure(
        preg_match('~^[/A-Za-z0-9._-]+$~D', $work) && !str_starts_with("$work/", realpath(ROOT) . '/'),
        'Build outside the repository',
    );
    mkdir($work, 0700, true);
    $cache = $args['cache'] ?? "$work/cache";
    directory($cache);
    objcMocks($work, realpath($cache), isset($args['download']), (int) $jobs);
}
