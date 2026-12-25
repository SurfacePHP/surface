#define PLUGIN_ID "secure_storage"
#include "abi.h"
#include "requests.h"
#include "../apple-keychain.h"

__attribute__((visibility("default"))) void surface_plugin_shutdown(void) {
    if (NSThread.isMainThread) [SurfaceKeychainRequest terminate:nil];
    else dispatch_async(dispatch_get_main_queue(), ^{ [SurfaceKeychainRequest terminate:nil]; });
}

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload) {
    return submit(operation, payload, ^(NSString *token) {
        NSString *bundle = NSProcessInfo.processInfo.environment[@"SURFACE_APP_ID"] ?: NSBundle.mainBundle.bundleIdentifier;
        if (!bundle.length) {
            finish_request(token, failure(@"Secure storage requires an application bundle identifier."));
            return;
        }
        keychain(operation, payload, [bundle stringByAppendingString:@".surface.secure-storage"],
            ^(id value, NSString *error) { finish_request(token, error ? failure(error) : success(value)); });
    });
}
