<?php

declare(strict_types=1);

// Retain package/class names from the disposable Android 15 image. Drop
// window identifiers and any unrelated activities.
function calendarWindow(string $line): ?string
{
    $pattern = '~\bmCurrentFocus=Window\{[a-f0-9]+ u0 (com\.(?:google\.android\.(?:calendar|gms)|android\.calendar))/([A-Za-z0-9_.$]+)\}~';
    if (!preg_match($pattern, $line, $m)) {
        return null;
    }
    $class = str_starts_with($m[2], '.') ? $m[1] . $m[2] : $m[2];
    return "$m[1]/$class";
}

function calendarOutcome(?string $before, ?string $after, string $text): ?string
{
    if ($before === null || $before !== $after) {
        return null;
    }
    if (str_starts_with($before, 'com.google.android.gms/com.google.android.gms.auth.uiflows.addaccount.')) {
        return 'account-required';
    }
    if (!preg_match('~^com\.(?:google\.)?android\.calendar/~', $before)) {
        return null;
    }
    if (str_contains($text, 'No calendars')) {
        return 'no-calendars';
    }
    return str_contains($text, 'Surface Meeting') ? 'editor' : null;
}

if (realpath($argv[0]) === __FILE__) {
    require_once __DIR__ . '/support.php';
    $window = static fn($name) => calendarWindow("  mCurrentFocus=Window{26e322b u0 $name}");
    $editor = $window('com.google.android.calendar/com.android.calendar.event.EditEventActivity');
    $account = $window('com.google.android.gms/.auth.uiflows.addaccount.AddAccountActivity');
    $foreign = 'com.example.unrelated/com.google.android.gms.auth.uiflows.addaccount.AddAccountActivity';
    ensure(
        $editor !== null
        && $account === $window(
            'com.google.android.gms/com.google.android.gms.auth.uiflows.addaccount.AddAccountActivity',
        )
        && calendarOutcome($editor, $editor, 'Surface Meeting') === 'editor'
        && calendarOutcome($editor, $editor, 'No calendars') === 'no-calendars'
        && calendarOutcome($account, $account, 'Checking info') === 'account-required',
        'Missing handler',
    );
    foreach ([
        [$editor,           $account,          'Checking info'],
        [$editor,           $account,          'Surface Meeting'],
        [$account,          $editor,           'Surface Meeting'],
        [$editor,           null,              'Surface Meeting'],
        [$editor,           $editor,           'Checking info'],
        [$editor,           $editor,           'June 2030'],
        [$editor,           $editor,           'Surface'],
        [$foreign,          $foreign,          'Surface Meeting'],
        [$window($foreign), $window($foreign), 'Surface Meeting'],
        [null,              null,              'No calendars'],
    ] as $sample) {
        ensure(calendarOutcome(...$sample) === null, 'Accepted a transient or unrelated window');
    }
    echo "PASS: calendar editor, missing calendar, account prompt and ten rejected transitions\n";
}
