# Shared with the host-independent offline installation test.
surface_php_profile() {
    local deps="$1"
    export LIBZIP_CFLAGS="-I$deps/include" LIBZIP_LIBS="-L$deps/lib -lzip -lz"
    export OPENSSL_CFLAGS="-I$deps/include" OPENSSL_LIBS="-L$deps/lib -lssl -lcrypto"
    php_features=(
        --enable-embed=shared --disable-all --enable-cli --disable-cgi
        --disable-phpdbg --without-pear --without-pcre-jit
        --disable-opcache-jit --enable-ctype --enable-filter
        --enable-tokenizer --enable-session --enable-fileinfo --enable-pcntl --enable-posix --enable-phar
        --with-zlib --with-openssl --with-zip --enable-pdo --with-pdo-sqlite
        --with-libxml --enable-xml --enable-dom --enable-simplexml --enable-xmlreader --enable-xmlwriter
        --enable-mbstring --disable-mbregex
    )
}

check_surface_php() {
    "$1" -n -r '
        $required = ["zip", "openssl", "Phar", "pdo_sqlite", "mbstring", "iconv", "dom", "xml", "tokenizer"];
        if ($missing = array_diff($required, get_loaded_extensions())) {
            fwrite(STDERR, "Missing PHP extensions: " . implode(", ", $missing) . PHP_EOL);
            exit(1);
        }
        echo PHP_VERSION, ", libzip ", ZipArchive::LIBZIP_VERSION, ", ", OPENSSL_VERSION_TEXT, PHP_EOL;
        exit((int) (PHP_VERSION !== "8.5.12" || ZipArchive::LIBZIP_VERSION !== "1.12.1"
            || !str_starts_with(OPENSSL_VERSION_TEXT, "OpenSSL 3.5.10 ")));
    '
}
