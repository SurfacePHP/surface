<?php
declare(strict_types=1);
require __DIR__.'/../display.php';
$ui = new TestDisplay(getenv('SURFACE_WEB_EVIDENCE') ?: ROOT.'/.surface/web-framework-gui');
$downloads = "$ui->dir/Downloads";
directory($downloads);
directory("$ui->dir/config");
file_put_contents("$ui->dir/config/user-dirs.dirs", "XDG_DOWNLOAD_DIR=\"$downloads\"\n");
$ui->env['XDG_CONFIG_HOME'] = "$ui->dir/config";
$ui->env['HOME'] = $ui->dir;
foreach (['laravel', 'symfony'] as $framework) {
    $project = (getenv('SURFACE_WEB_FIXTURES') ?: ROOT.'/.surface/web-framework-fixtures')."/$framework";
    if (!is_file("$project/surface.web.json")) {
        run([SDK, 'wrap', $project, '--prepare']);
    }
    $config = readJson("$project/surface.web.json");
    ensure($config->framework === $framework, 'Framework detection failed');
    $bundle = "$ui->dir/$framework";
    run([SDK, 'build', $project, $bundle]);
    if ($override = getenv('SURFACE_WEB_TEST_BIN')) {
        copy($override, "$bundle/surface-web.bin");
    }
    copy(__DIR__.'/upload.js', "$bundle/app/public/upload.js");
    $page = "$bundle/app/".($framework === 'laravel' ? 'resources/views/welcome.blade.php' : 'templates/welcome.html.twig');
    file_put_contents($page, str_replace('</body>', '<script src="/upload.js"></script></body>', file_get_contents($page)));
    $ui->start(["$bundle/surface"], $config->title, $framework);
    ensure(str_contains($ui->visible("$framework-0", 'Count: 0'), 'Fresh profile'), 'Cookie leaked from another app');
    foreach ([1, 2] as $count) {
        $ui->press('Increment');
        $ui->visible("$framework-$count", "Count: $count");
    }
    if ($framework === 'laravel') {
        $ui->press('Advance');
        ensure(str_contains($ui->visible('livewire', 'Livewire: 1'), 'Count: 2'), 'Lost count');
    }
    $ui->press('Passcode');
    $ui->type('1234');
    // Submit the focused password field through WebKit. The adjacent
    // masked characters can merge with the Login label in OCR.
    $ui->command('key', 'enter');
    $ui->visible("$framework-login", 'Alice');
    $ui->close();
    $ui->start(["$bundle/surface"], $config->title, $framework);
    $restored = $ui->visible("$framework-restored", 'Count: 2');
    ensure(str_contains($restored, 'Alice') && str_contains($restored, 'Restored profile'), $restored);
    $ui->press('Increment');
    ensure(str_contains($ui->visible("$framework-3", 'Count: 3'), 'Alice'), 'Session expired');
    $ui->press('Draft');
    $draft = '';
    foreach (['sur', 'face', 'php'] as $chunk) {
        $ui->type($chunk);
        $draft .= $chunk;
        $ui->visible("$framework-draft", "Preview: $draft");
    }
    $ui->press('Save');
    $ui->visible("$framework-save", 'Saved: surfacephp');
    $ui->press('Verify');
    $ui->visible("$framework-upload", 'Uploads passed');
    $ui->press('Export');
    $csv = "$downloads/$framework.csv";
    until(fn() => is_file($csv) && file_get_contents($csv) === "user,count\nAlice,3\n", 'CSV download');
    $ui->press('Report');
    $pdf = "$downloads/$framework.pdf";
    until(fn() => is_file($pdf) && str_ends_with(file_get_contents($pdf), "%%EOF\n"), 'PDF download');
    ensure(str_contains(output(['pdftotext', $pdf, '-']), 'Count: 3'), 'Wrong PDF');
    $ui->close();
    echo "$framework: login, restart, CSRF, draft, uploads and downloads passed\n";
}
