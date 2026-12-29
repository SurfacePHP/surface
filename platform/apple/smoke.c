#include <TargetConditionals.h>
#include <sapi/embed/php_embed.h>

#if TARGET_OS_IOS && (!defined(HAVE_ZIP) || !defined(HAVE_OPENSSL_EXT) || !defined(HAVE_ZLIB))
#error "iOS embed requires zip, openssl and zlib"
#endif

int main(int argc, char **argv) {
    php_embed_module.php_ini_ignore = 1;
    if (php_embed_init(argc, argv) == FAILURE) {
        return 1;
    }
    int status = zend_eval_string("echo PHP_VERSION, PHP_EOL;", NULL, "surface smoke");
#if TARGET_OS_IOS
    zval result;
    ZVAL_UNDEF(&result);
    if (zend_eval_string(
            "extension_loaded('zip') && extension_loaded('openssl') && extension_loaded('zlib')"
            " && ZipArchive::LIBZIP_VERSION === '1.12.1'"
            " && str_starts_with(OPENSSL_VERSION_TEXT, 'OpenSSL 3.5.10 ')"
            " && gzuncompress(gzcompress('ios')) === 'ios'"
            " && openssl_digest('ios', 'sha256') === hash('sha256', 'ios')",
            &result, "surface iOS extensions") != SUCCESS || Z_TYPE(result) != IS_TRUE) {
        status = FAILURE;
    }
    zval_ptr_dtor(&result);
#endif
    php_embed_shutdown();
    return status == SUCCESS ? 0 : 1;
}
