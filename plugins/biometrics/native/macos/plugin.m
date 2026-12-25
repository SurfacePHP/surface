#include "../apple-auth.h"
#define PLUGIN_ID "biometrics"
#include "abi.h"
#include "requests.h"

__attribute__((visibility("default"))) void surface_plugin_shutdown(void) {
    if (NSThread.isMainThread) cancelBiometric();
    else dispatch_async(dispatch_get_main_queue(), ^{ cancelBiometric(); });
}

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload) {
    return submit(operation, payload, ^(NSString *token) {
        authenticateBiometrics(operation, payload, ^(id value, NSString *error) {
            finish_request(token, error ? failure(error) : success(value));
        });
    });
}
