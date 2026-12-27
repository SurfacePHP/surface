<?php

declare(strict_types=1);

require __DIR__ . '/jvm-fixtures.php';

$args = options(['source']);
$plugin = realpath(($args['source'] ?? ROOT . '/plugins') . '/admob/android/AdMob.java');
$host = ROOT . '/platform/android/SurfacePlugin.java';
$test = __DIR__ . '/AdMobCallbacks.java';
$fixtures = __DIR__ . '/admob.java.txt';
$extras = [];
foreach (['Rewarded' => '5224354917', 'Interstitial' => '1033173712'] as $kind => $unit) {
    $name = $kind . 'Ad';
    $qualified = 'com.google.android.gms.ads.' . strtolower($kind) . ".$name";
    $extras[$qualified . 'LoadCallback'] = <<<JAVA
        class {$name}LoadCallback {
            public void onAdLoaded($name ad) {}
            public void onAdFailedToLoad(LoadAdError error) {}
        }
        JAVA;
    $params = $kind === 'Rewarded' ? ', Consumer<RewardItem> listener' : '';
    $statement = $params ? 'reward = listener;' : '';
    $extras[$qualified] = <<<JAVA
        class $name {
            public static {$name}LoadCallback result;
            public static boolean fail;
            public FullScreenContentCallback callback;
            public Consumer<RewardItem> reward;
            public boolean visible;
            public static void load(Activity host, String unit, AdRequest request, {$name}LoadCallback cb) {
                assert unit.equals("ca-app-pub-3940256099942544/$unit");
                if (fail) throw new IllegalStateException();
                result = cb;
            }
            public void setFullScreenContentCallback(FullScreenContentCallback cb) { callback = cb; }
            public void show(Activity host$params) {
                if (fail) throw new IllegalStateException();
                assert !visible;
                visible = true;
                $statement
            }
        }
        JAVA;
}
$work = temporary(sys_get_temp_dir(), 'ads-');
try {
    $stubs = javaFixtures($fixtures, $work, <<<'JAVA'
        import java.util.*;
        import java.util.function.Consumer;
        import android.app.Activity;
        import android.view.*;
        import com.google.android.gms.ads.*;
        import com.google.android.gms.ads.rewarded.RewardItem;
        JAVA, $extras);
    ensure(count($stubs) === 24, 'Incomplete AdMob fixtures');
    javaInputs([$plugin, $host, $test, __FILE__, __DIR__ . '/jvm-fixtures.php', $fixtures]);
    javaTest(
        [
            'javac',
            '-J-Xmx192m',
            '-J-XX:ActiveProcessorCount=1',
            '-J-XX:+UseSerialGC',
            '--release',
            '8',
            '-d',
            $work,
            $plugin,
            $host,
            $test,
            ...$stubs,
        ],
        45,
        $work,
    );
    javaTest(
        ['java', '-Xmx128m', '-XX:ActiveProcessorCount=1', '-XX:+UseSerialGC', '-ea', '-cp', $work, 'AdMobCallbacks'],
        15,
        $work,
    );
} finally {
    removeTree($work);
}
