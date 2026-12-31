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
        && !$title
        && !$empty
    ) {
        // On the isolated emulator Google Play services can finish the
        // account check before the first frame. The full Wi-Fi error also
        // contains "network connection", which alone describes a prompt.
        if (str_contains($text, 'temporary problem') || str_contains($text, 'another Wi-Fi network')) {
            $network =
                "Something went wrong You don't have a network connection. "
                . 'This could be a temporary problem. Try again or connect to another Wi-Fi network.';
            return $before === 'com.google.android.gms/com.google.android.gms.auth.uiflows.addaccount.ErrorActivity'
            && ($text === $network || str_ends_with($text, " $network"))
            && !str_contains($text, 'Checking info')
            && !str_contains($text, 'communicating with Google')
                ? 'account-unreachable'
                : null;
        }
        if (str_contains($text, 'Something went wrong') || str_contains($text, 'communicating with Google')) {
            return $before === 'com.google.android.gms/com.google.android.gms.auth.uiflows.addaccount.ErrorActivity'
            && preg_match(
                '/\bSomething went wrong There was a problem communicating with Google servers\.? Try again later\b/',
                $text,
            )
            && !str_contains($text, 'Checking info')
            && !str_contains($text, 'network connection')
                ? 'account-unreachable'
                : null;
        }
        return str_contains($text, 'Checking info') || str_contains($text, 'network connection')
            ? 'account-required'
            : null;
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

// On the 1080x2400 emulator the compact contact editor is a bottom
// sheet. The caller's Pending status remains visible above the sheet.
// Keep all words on the full-screen agenda and calendar activities.
function intentText(string $label, array $words): string
{
    if ($label === 'Contact') {
        $words = array_filter($words, static fn($word) => $word['y'] >= 1152);
    }
    return implode(' ', array_column($words, 'text'));
}

function intentReady(string $label, ?string $before, ?string $after, string $text): bool
{
    if ($before === null || $before !== $after || str_contains($text, 'Pending')) {
        return false;
    }
    $editor = '~^com\.(?:google\.)?android\.(?:apps\.)?contacts/[\w.$]+\.ContactsEditorlite(?:Activity)?$~D';
    return match ($label) {
        'Contact' => preg_match($editor, $before)
            && preg_match('/\bAdd to contacts\b.*\bSurface\b.*\bProbe\b.*\b555-?0100\b/', $text),
        'Agenda' => preg_match('~^com\.(?:google\.)?android\.calendar/~', $before)
            && str_contains($text, 'Jun')
            && str_contains($text, '2030'),
        default => false,
    };
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require_once __DIR__ . '/support.php';
    $window = static fn($name) => calendarWindow("  mCurrentFocus=Window{26e322b u0 $name}");
    $editor = $window('com.google.android.calendar/com.android.calendar.event.EditEventActivity');
    $account = $window('com.google.android.gms/.auth.uiflows.addaccount.AddAccountActivity');
    $error = $window('com.google.android.gms/.auth.uiflows.addaccount.ErrorActivity');
    $offline = 'Something went wrong There was a problem communicating with Google servers. Try again later.';
    $wifi =
        "Something went wrong You don't have a network connection. This could be a temporary problem. "
        . 'Try again or connect to another Wi-Fi network.';
    $foreign = 'com.example.unrelated/com.google.android.gms.auth.uiflows.addaccount.AddAccountActivity';
    ensure(
        $editor !== null
        && $account === $window(
            'com.google.android.gms/com.google.android.gms.auth.uiflows.addaccount.AddAccountActivity',
        )
        && calendarOutcome($editor, $editor, 'Surface Meeting') === 'editor'
        && calendarOutcome($editor, $editor, 'No calendars') === 'no-calendars'
        && calendarOutcome($account, $account, 'Checking info') === 'account-required'
        && calendarOutcome($error, $error, 'You do not have a network connection.') === 'account-required'
        && calendarOutcome($error, $error, "7:48 O $wifi") === 'account-unreachable'
        && calendarOutcome($error, $error, $offline) === 'account-unreachable',
        'Missing handler',
    );
    $rejected = 0;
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
        [$error,            $error,            'Something went wrong'],
        [$error,            $error,            str_replace('Google', 'another service', $offline)],
        [$error,            $error,            str_replace('Try again later.', '', $offline)],
        [$error,            $account,          $offline],
        [$account,          $account,          $offline],
        [$editor,           $editor,           $offline],
        [$error,            $error,            "Pending $offline"],
        [$error,            $error,            "Checking info... $offline"],
        [$error,            $error,            "Surface Meeting $offline"],
        [$error,            $error,            "No calendars $offline"],
        [$error,            $account,          $wifi],
        [$account,          $account,          $wifi],
        [$error,            $error,            "Checking info... $wifi"],
        [$error,            $error,            "Pending $wifi"],
        [$error,            $error,            "$offline $wifi"],
        [$error,            $error,            "$wifi No connection"],
        [$error,            $error,            str_replace('Something went wrong ', '', $wifi)],
        [$error,            $error,            str_replace('another Wi-Fi network.', 'a different service.', $wifi)],
        [$error,            $error,            "Something went wrong You don't have a network connection."],
    ] as $sample) {
        ensure(calendarOutcome(...$sample) === null, 'Accepted a transient or unrelated window');
        ++$rejected;
    }
    $contact = contactWindow('mCurrentFocus=Window{6ad0 u0 com.google.android.contacts/.ContactsEditorliteActivity}');
    $details = 'Add to contacts First name Surface Last name Probe Phone 555-0100';
    $sheet = [
        ['y' => 210, 'text' => 'Pending'],
        ['y' => 1100, 'text' => 'Speech: available'],
        ['y' => 1236, 'text' => 'Add to contacts'],
        ['y' => 1490, 'text' => 'First name Surface'],
        ['y' => 1680, 'text' => 'Last name Probe'],
        ['y' => 1894, 'text' => 'Phone 555-0100'],
    ];
    $compact = 'com.google.android.contacts/com.google.android.apps.contacts.editorlite.ContactsEditorlite';
    ensure(
        intentReady('Contact', $contact, $contact, $details)
        && intentText('Contact', $sheet) === $details
        && intentReady('Contact', $compact, $compact, intentText('Contact', $sheet))
        && str_starts_with(intentText('Agenda', $sheet), 'Pending ')
        && intentReady('Agenda', $editor, $editor, 'June 2030')
        && contactWindow('mCurrentFocus=Window{6ad0 u0 com.example.contacts/.ContactsEditorliteActivity}') === null,
        'Missing contact editor or agenda',
    );
    foreach ([
        ['Contact', $contact, $contact, '1:23 L Pending Push: no provider configured Speech: available'],
        ['Contact', $contact, $contact, 'Pending ' . $details],
        ['Contact', $contact, $contact, str_replace('555-0100', '555-0101', $details)],
        ['Contact', $contact, $contact, str_replace('Probe', '', $details)],
        ['Contact', $contact, $contact, $details . '1'],
        ['Contact', $contact, $contact, 'Surface Probe 555-0100'],
        ['Contact', $compact, $compact, intentText('Contact', [['y' => 200, 'text' => $details]])],
        ['Contact', $compact, $compact, intentText('Contact', [...$sheet, ['y' => 1152, 'text' => 'Pending']])],
        ['Contact', $compact, $compact, intentText('Contact', array_slice($sheet, 0, 5))],
        ['Contact', $compact . 'Other', $compact . 'Other', $details],
        ['Contact', $contact, $editor, $details],
        ['Contact', $editor, $editor, $details],
        ['Contact', null, null, $details],
        ['Agenda', $editor, $editor, 'June 2026'],
        ['Agenda', $editor, $editor, 'Pending June 2030'],
        ['Agenda', $editor, $account, 'June 2030'],
        ['Agenda', $account, $account, 'June 2030'],
    ] as $sample) {
        ensure(!intentReady(...$sample), 'Accepted stale or unrelated contact or agenda');
        ++$rejected;
    }
    echo "PASS: calendar, account prompt and offline error, contact sheet and agenda, $rejected rejected transitions\n";
}
