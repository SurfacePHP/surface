#define PLUGIN_ID "network"
#include "abi.h"
#include "requests.h"
#include "../apple-path.h"

__attribute__((visibility("default"))) void surface_plugin_shutdown(void) {
    if (NSThread.isMainThread) [SurfacePathRequest terminate:nil];
    else dispatch_async(dispatch_get_main_queue(), ^{ [SurfacePathRequest terminate:nil]; });
}

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload) {
    return submit(operation, payload, ^(NSString *token) {
        if (![operation isEqual:@"status"]) {
            finish_request(token, failure(@"Unknown network operation.")); return;
        }
        [SurfacePathRequest status:^(id value, NSString *error) {
            finish_request(token, error ? failure(error) : success(value));
        }];
    });
}
