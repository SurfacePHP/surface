# surfacephp/printing

Use `surface plugin add printing` from the candidate catalog and rebuild your
native Android or iOS app. Accepts existing PDF bytes, including reports from
the optional `surfacephp/pdf` package.

```php
use Surface\Printing\Printing;

// Invoke from a Print button while the app is visible.
Printing::pdf(file_get_contents($reportPath), 'Invoice')->then(
    static fn(string $result) => print($result),
    static fn(Throwable $e) => error_log($e->getMessage()),
);
```

`available()` checks system printing support. It does not discover printers.
Input is limited to 8 MiB, with a nonblank UTF-8 title of up to 128 bytes.
Use trusted PDFs: header and trailer checks do not validate PDF content.
The OS controls the dialog, printer selection and cancellation. Android
supplies the complete original PDF to the spooler. `submitted` means the job
was handed off; `cancelled` means the dialog ended without submission.
Physical delivery is unknown. Handle `busy`, `unavailable` and `failed`.

`php packages/printing/tests/api.php` simulates the dialog. Automated mobile
probes check capability only and never submit a job.
