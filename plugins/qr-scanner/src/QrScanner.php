<?php

declare(strict_types=1);

namespace Surface\QrScanner;

use Surface\Native;
use Surface\NativeRequest;

final class QrScanner
{
    /** Resolves to the decoded text or null on cancellation. */
    public static function scan(bool $includeBarcodes = false): NativeRequest
    {
        return Native::request('qr_scanner', 'scan', ['includeBarcodes' => $includeBarcodes]);
    }
}
