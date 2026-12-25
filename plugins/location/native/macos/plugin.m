#define PLUGIN_ID "location"
#include "abi.h"
#include "requests.h"
#include "../apple-location.h"

__attribute__((visibility("default"))) void surface_plugin_shutdown(void) {
    if (NSThread.isMainThread) [activeLocation finish:@NO error:nil];
    else dispatch_async(dispatch_get_main_queue(), ^{ [activeLocation finish:@NO error:nil]; });
}

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload) {
    return submit(operation, payload, ^(NSString *token) {
        currentLocation(operation, ^(id value, NSString *error) {
            finish_request(token, error ? failure(error) : success(value));
        });
    });
}
