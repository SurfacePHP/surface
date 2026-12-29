<?php

declare(strict_types=1);

namespace Surface\VCard;

use InvalidArgumentException;

final class VCard
{
    /** One vCard 4.0, using text contact fields. */
    public static function export(string $name, array $phones = [], array $emails = [], string $note = ''): string
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Missing formatted name');
        }
        $out = "BEGIN:VCARD\r\nVERSION:4.0\r\n";
        foreach (['FN' => [$name], 'TEL;VALUE=text' => $phones, 'EMAIL' => $emails, 'NOTE' => [$note]] as $key => $values) {
            foreach ($values as $value) {
                if (!is_string($value) || !preg_match('//u', $value) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
                    throw new InvalidArgumentException('Invalid contact text');
                }
                $line = "$key:" . strtr($value, ["\\" => "\\\\", ',' => '\,', "\r\n" => '\n', "\r" => '\n', "\n" => '\n']);
                for ($start = 0; $start < strlen($line); $start = $end) {
                    $end = min(strlen($line), $start + ($start ? 74 : 75));
                    while (isset($line[$end]) && (ord($line[$end]) & 192) === 128) {
                        --$end;
                    }
                    $out .= ($start ? ' ' : '') . substr($line, $start, $end - $start) . "\r\n";
                }
            }
        }
        return $out . "END:VCARD\r\n";
    }

    /** Read the text fields written by export(), ignoring unrelated properties. */
    public static function read(string $card): array
    {
        $lines = explode("\n", trim(preg_replace('/\r?\n[ \t]/', '', str_replace("\r\n", "\n", $card)), "\n"));
        if (array_shift($lines) !== 'BEGIN:VCARD' || array_shift($lines) !== 'VERSION:4.0'
            || array_pop($lines) !== 'END:VCARD' || !preg_match('//u', $card)) {
            throw new InvalidArgumentException('Expected one UTF-8 vCard 4.0');
        }
        $result = ['name' => '', 'phones' => [], 'emails' => [], 'note' => ''];
        foreach ($lines as $line) {
            if (!str_contains($line, ':')) {
                throw new InvalidArgumentException('Invalid property');
            }
            [$key, $raw] = explode(':', $line, 2);
            $value = strtr($raw, ["\\\\" => "\\", '\,' => ',', '\n' => "\n"]);
            switch (strtoupper(explode(';', $key)[0])) {
                case 'FN': $result['name'] = $value; break;
                case 'TEL': $result['phones'][] = $value; break;
                case 'EMAIL': $result['emails'][] = $value; break;
                case 'NOTE': $result['note'] = $value; break;
                case 'BEGIN':
                case 'END': throw new InvalidArgumentException('Multiple cards');
            }
        }
        if (trim($result['name']) === '') {
            throw new InvalidArgumentException('Missing name');
        }
        return $result;
    }
}
