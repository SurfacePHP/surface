#include <sapi/embed/php_embed.h>

/* Run as the adb shell user. No network or writable /tmp is required. */
static const char probe[] =
    "(static function () {"
    "    if (PHP_VERSION !== '8.5.12' || !extension_loaded('zip') || !extension_loaded('openssl')"
    "        || !extension_loaded('zlib') || ZipArchive::LIBZIP_VERSION !== '1.12.1'"
    "        || !str_starts_with(OPENSSL_VERSION_TEXT, 'OpenSSL 3.5.10 ')"
    "        || !in_array('tls', stream_get_transports(), true)) return false;"
    "    $data = json_encode(['answer' => 42]);"
    "    if ($data !== '{\"answer\":42}' || gzdecode(gzencode($data)) !== $data"
    "        || openssl_digest($data, 'sha256') !== hash('sha256', $data)) return false;"
    "    $path = tempnam('/data/local/tmp', 'surface-');"
    "    if ($path === false) return false;"
    "    try {"
    "        $zip = new ZipArchive();"
    "        return $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true"
    "            && $zip->addFromString('answer.json', $data)"
    "            && $zip->setCompressionName('answer.json', ZipArchive::CM_DEFLATE)"
    "            && $zip->close() && $zip->open($path, ZipArchive::RDONLY) === true"
    "            && $zip->getFromName('answer.json') === $data && $zip->close();"
    "    } finally { unset($zip); unlink($path); }"
    "})()";

int main(void)
{
    char name[] = "surface-php-smoke";
    char *argv[] = {name, NULL};
    php_embed_module.php_ini_ignore = 1;
    if (php_embed_init(1, argv) == FAILURE) {
        return 1;
    }

    volatile int ok = 0;
    zend_first_try {
        zval result;
        ZVAL_UNDEF(&result);
        if (zend_eval_string(probe, &result, "SurfacePHP smoke") == SUCCESS &&
            Z_TYPE(result) == IS_TRUE) {
            ok = 1;
        }
        zval_ptr_dtor(&result);
    } zend_catch {
        ok = 0;
    } zend_end_try();

    php_embed_shutdown();
    return ok ? 0 : 2;
}
