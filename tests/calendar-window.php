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
    if ($before === null || $before !== $after || str_contains($text, 'Pending')) {
        return null;
    }
    $title = str_contains($text, 'Surface Meeting');
    $empty = str_contains($text, 'No calendars');
    if (
        str_starts_with($before, 'com.google.android.gms/com.google.android.gms.auth.uiflows.addaccount.')
        && (str_contains($text, 'Checking info') || str_contains($text, 'network connection'))
        && !$title
        && !$empty
    ) {
        return 'account-required';
    }
    if (!preg_match('~^com\.(?:google\.)?android\.calendar/~', $before) || $title === $empty) {
        return null;
    }
    return $empty ? 'no-calendars' : 'editor';
}

function contactWindow(string $line): ?string
{
    $pattern = '~\bmCurrentFocus=Window\{[a-f0-9]+ u0 (com\.(?:google\.)?android\.(?:apps\.)?contacts)/([A-Za-z0-9_.$]+)\}~';
    if (!preg_match($pattern, $line, $m)) {
        return null;
    }
    $class = str_starts_with($m[2], '.') ? $m[1] . $m[2] : $m[2];
    return "$m[1]/$class";
}

function intentReady(string $label, ?string $before, ?string $after, string $text): bool
{
    if ($before === null || $before !== $after || str_contains($text, 'Pending')) {
        return false;
    }
    return match ($label) {
        'Contact' => preg_match('~^com\.(?:google\.)?android\.(?:apps\.)?contacts/~', $before)
            && str_contains($text, 'Surface')
            && str_contains($text, 'Probe')
            && str_contains(str_replace('-', '', $text), '5550100'),
        'Agenda' => preg_match('~^com\.(?:google\.)?android\.calendar/~', $before)
            && str_contains($text, 'Jun')
            && str_contains($text, '2030'),
        default => false,
    };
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
        [$account,          $account,          ''],
        [$account,          $account,          'Surface Meeting'],
        [$account,          $account,          'Checking info... Pending'],
        [$account,          $account,          'No calendars Checking info...'],
        [$editor,           $editor,           'No calendars Surface Meeting'],
        [$editor,           $editor,           'Surface Meeting Pending'],
        [$account,          $account,          'Jun 2030'],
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
    $contact = contactWindow('mCurrentFocus=Window{6ad0 u0 com.google.android.contacts/.ContactsEditorliteActivity}');
    $details = 'Surface Probe 555-0100';
    ensure(
        intentReady('Contact', $contact, $contact, $details)
        && intentReady('Agenda', $editor, $editor, 'June 2030')
        && contactWindow('mCurrentFocus=Window{6ad0 u0 com.example.contacts/.ContactsEditorliteActivity}') === null,
        'Missing contact editor or agenda',
    );
    foreach ([
        ['Contact', $contact, $contact, '1:23 L Pending Push: no provider configured Speech: available'],
        ['Contact', $contact, $contact, 'Pending ' . $details],
        ['Contact', $contact, $contact, 'Surface Probe 555-0101'],
        ['Contact', $contact, $contact, 'Surface 555-0100'],
        ['Contact', $contact, $editor, $details],
        ['Contact', $editor, $editor, $details],
        ['Contact', null, null, $details],
        ['Agenda', $editor, $editor, 'June 2026'],
        ['Agenda', $editor, $account, 'June 2030'],
        ['Agenda', $account, $account, 'June 2030'],
    ] as $sample) {
        ensure(!intentReady(...$sample), 'Accepted stale or unrelated contact or agenda');
    }
    echo "PASS: calendar editor, missing calendar, account prompt, contact and agenda, 27 rejected transitions\n";
}
