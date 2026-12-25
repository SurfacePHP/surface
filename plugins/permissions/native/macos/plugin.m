#define PLUGIN_ID "permissions"
#include "abi.h"
#include "requests.h"
#include "../apple-permissions.h"

__attribute__((visibility("default"))) void surface_plugin_shutdown(void) {
    if (NSThread.isMainThread) cancelPermissions();
    else dispatch_async(dispatch_get_main_queue(), ^{ cancelPermissions(); });
}

static NSDictionary *dispatch(NSString *op, NSDictionary *args) {
    return submit(op, args, ^(NSString *token) {
        surfacePermission(op, args, ^(id value, NSString *error) {
            finish_request(token, error ? failure(error) : success(value));
        });
    });
}
