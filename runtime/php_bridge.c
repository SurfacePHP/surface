#if defined(PHP_WIN32) && defined(__clang__)
/* The official MSVC-built PHP DLL does not export Zend's specialized
 * allocators, even though clang-cl detects __builtin_constant_p. */
#include <Zend/zend_portability.h>
#undef HAVE_BUILTIN_CONSTANT_P
#endif
#include <sapi/embed/php_embed.h>
#include <Zend/zend_exceptions.h>
#include <ext/json/php_json.h>
#include <stdlib.h>
#include <string.h>

#ifdef __ANDROID__
#include <android/log.h>
#define SURFACE_DIAGNOSTIC(...) __android_log_print(ANDROID_LOG_DEBUG, "SurfacePHP", __VA_ARGS__)
#else
#define SURFACE_DIAGNOSTIC(...) ((void)0)
#endif

#ifdef __ANDROID__
static void surface_android_ini_defaults(HashTable *configuration) {
    zval value;
    ZVAL_NEW_STR(&value, zend_string_init("0", sizeof("0") - 1, 1));
    zend_hash_str_update(configuration, "opcache.enable", sizeof("opcache.enable") - 1, &value);
    ZVAL_NEW_STR(&value, zend_string_init("1", sizeof("1") - 1, 1));
    zend_hash_str_update(configuration, "log_errors", sizeof("log_errors") - 1, &value);
}

static void surface_android_log(const char *message, int type) {
    (void)type;
    __android_log_write(ANDROID_LOG_ERROR, "SurfacePHP", message);
}
#endif

static int poisoned;

extern char *surface_native_dispatch(const char *, size_t, const char *, size_t, const char *, size_t);
extern void surface_native_result_free(char *);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_surface_native_call, 0, 3, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, plugin, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, operation, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, payload, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(surface_native_call) {
    char *plugin, *operation, *payload;
    size_t plugin_len, operation_len, payload_len;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_STRING(plugin, plugin_len)
        Z_PARAM_STRING(operation, operation_len)
        Z_PARAM_STRING(payload, payload_len)
    ZEND_PARSE_PARAMETERS_END();

    char *result = surface_native_dispatch(plugin, plugin_len, operation, operation_len, payload, payload_len);
    if (!result) {
        RETURN_STRING("{\"ok\":false,\"error\":\"Native plugin dispatch failed\"}");
    }
    RETVAL_STRING(result);
    surface_native_result_free(result);
}

#ifdef PHP_WIN32
extern char *surface_native_prepare_dispatch(const char *, size_t);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_surface_native_prepare, 0, 1, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, plugin, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(surface_native_prepare) {
    char *plugin;
    size_t plugin_len;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STRING(plugin, plugin_len)
    ZEND_PARSE_PARAMETERS_END();
    char *result = surface_native_prepare_dispatch(plugin, plugin_len);
    if (!result) {
        RETURN_STRING("{\"ok\":false,\"error\":\"Native plugin preparation failed\"}");
    }
    RETVAL_STRING(result);
    surface_native_result_free(result);
}
#endif

static const zend_function_entry surface_functions[] = {
    ZEND_FE(surface_native_call, arginfo_surface_native_call)
#ifdef PHP_WIN32
    ZEND_FE(surface_native_prepare, arginfo_surface_native_prepare)
#endif
    ZEND_FE_END
};

/* Register the bridge during MINIT. PHP's optimizer and reflection both
 * require an owning module for internal functions (e.g. function_exists). */
static zend_module_entry surface_host = {
    STANDARD_MODULE_HEADER,
    "surface_host",
    surface_functions,
    NULL, NULL, NULL, NULL, NULL,
    NO_VERSION_YET,
    STANDARD_MODULE_PROPERTIES
};

static int surface_startup(sapi_module_struct *sapi) {
    return php_module_startup(sapi, &surface_host);
}

void surface_php_stop(void) {
    SURFACE_DIAGNOSTIC("PHP shutdown");
    zend_first_try {
        php_embed_shutdown();
    } zend_catch {
    } zend_end_try();
}

int surface_php_start(const char *path) {
    static char name[] = "surface";
    static char *argv[] = {name, NULL};
    poisoned = 0;
    SURFACE_DIAGNOSTIC("PHP startup");
    php_embed_module.startup = surface_startup;
#ifdef __ANDROID__
    /* Android's app sandbox does not allow OPcache's memfd locking.
     * This single-request runtime does not need an opcode cache. */
    php_embed_module.php_ini_ignore = 1;
    php_embed_module.ini_defaults = surface_android_ini_defaults;
    php_embed_module.log_message = surface_android_log;
#endif
    if (php_embed_init(1, argv) == FAILURE) return 0;

    volatile int ok = 0;
    zend_file_handle file;
    zend_stream_init_filename(&file, path);
    zend_first_try {
        ok = zend_execute_scripts(ZEND_REQUIRE, NULL, 1, &file) == SUCCESS && !EG(exception);
        zend_destroy_file_handle(&file);
        if (EG(exception)) {
            SURFACE_DIAGNOSTIC("PHP startup exception type=%s", ZSTR_VAL(EG(exception)->ce->name));
            /* A failed compile leaves ParseError pending. Zend only reports
             * uncaught exceptions itself once it has an op array to run. */
            zend_exception_error(EG(exception), E_ERROR);
        }
    } zend_catch {
        ok = 0;
    } zend_end_try();
    if (!ok) surface_php_stop();
    SURFACE_DIAGNOSTIC("PHP startup result=%d", ok);
    return ok;
}

// kind: 0=null, 1=string, 2=false, 3=true, 4=double, 5=JSON.
static char *surface_php_invoke(const char *id, size_t id_len, const char *event,
                         int kind, const char *value, size_t value_len, double number,
                         int *tick_status) {
    if (tick_status) *tick_status = -1;
    if (poisoned) return NULL;
    if (!tick_status)
        SURFACE_DIAGNOSTIC("PHP render event=%s kind=%d", id ? (kind == 0 ? "click" : "change") : "snapshot", kind);
    char *volatile output = NULL;
    // A host frame lets Zend propagate exceptions to the embedding caller
    // instead of treating a callback exception as an uncaught fatal error.
    zend_execute_data host_frame = {0};
    zend_execute_data *previous_frame = EG(current_execute_data);
    zend_first_try {
        EG(current_execute_data) = &host_frame;
        zval callable, result, args[3];
        ZVAL_STRING(&callable, tick_status ? "Surface\\App::tick" :
            (id ? "Surface\\App::dispatch" : "Surface\\App::snapshot"));
        ZVAL_UNDEF(&result);
        if (id) {
            ZVAL_STRINGL(&args[0], id, id_len);
            ZVAL_STRING(&args[1], event);
            if (kind == 1) ZVAL_STRINGL(&args[2], value, value_len);
            else if (kind == 2 || kind == 3) ZVAL_BOOL(&args[2], kind == 3);
            else if (kind == 4) ZVAL_DOUBLE(&args[2], number);
            else if (kind == 5) {
                ZVAL_NULL(&args[2]);
                // The PHP JSON scanner expects a terminating NUL even with a
                // length argument. Rust's UTF-8 string buffer has no sentinel.
                zend_string *json = zend_string_init(value, value_len, 0);
                php_json_decode_ex(&args[2], ZSTR_VAL(json), ZSTR_LEN(json),
                    PHP_JSON_OBJECT_AS_ARRAY | PHP_JSON_THROW_ON_ERROR, 512);
                zend_string_release(json);
            }
            else ZVAL_NULL(&args[2]);
        }
        if (tick_status && !zend_is_callable(&callable, 0, NULL)) {
            // Older SDK applications do not implement the optional timer hook.
            *tick_status = 0;
        } else if (!EG(exception) && call_user_function(NULL, NULL, &callable, &result, id ? 3 : 0, args) == SUCCESS
            && !EG(exception)) {
            if (Z_TYPE(result) == IS_STRING && !memchr(Z_STRVAL(result), '\0', Z_STRLEN(result))) {
                output = malloc(Z_STRLEN(result) + 1);
                if (output) {
                    memcpy(output, Z_STRVAL(result), Z_STRLEN(result) + 1);
                    if (tick_status) *tick_status = 1;
                }
            } else if (tick_status && Z_TYPE(result) == IS_NULL) {
                *tick_status = 0;
            }
        }
        zval_ptr_dtor(&callable);
        if (id) for (int i = 0; i < 3; i++) zval_ptr_dtor(&args[i]);
        if (!Z_ISUNDEF(result)) zval_ptr_dtor(&result);
        if (EG(exception)) {
            if (tick_status) *tick_status = -1;
            SURFACE_DIAGNOSTIC("PHP callback exception type=%s", ZSTR_VAL(EG(exception)->ce->name));
#ifndef __ANDROID__
            zval message;
            zval *detail = zend_read_property(EG(exception)->ce, EG(exception),
                "message", sizeof("message") - 1, 1, &message);
            fprintf(stderr, "SurfacePHP callback exception %s: %s\n",
                ZSTR_VAL(EG(exception)->ce->name),
                Z_TYPE_P(detail) == IS_STRING ? Z_STRVAL_P(detail) : "");
#endif
            zend_clear_exception();
        }
    } zend_catch {
        free(output);
        output = NULL;
        poisoned = 1;
        if (tick_status) *tick_status = -1;
    } zend_end_try();
    EG(current_execute_data) = previous_frame;
    if (!tick_status)
        SURFACE_DIAGNOSTIC("PHP render success=%d", output != NULL);
    return output;
}

char *surface_php_render(const char *id, size_t id_len, const char *event,
                         int kind, const char *value, size_t value_len, double number) {
    return surface_php_invoke(id, id_len, event, kind, value, value_len, number, NULL);
}

char *surface_php_tick(int *status) {
    return surface_php_invoke(NULL, 0, NULL, 0, NULL, 0, 0.0, status);
}

void surface_php_free(char *value) { free(value); }
