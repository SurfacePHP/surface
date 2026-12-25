#import <Foundation/Foundation.h>
#import <TargetConditionals.h>
#include <stdint.h>
#include <stdlib.h>
#include <string.h>

uint32_t surface_plugin_device_abi_version(void) { return 1; }
const char *surface_plugin_device_id(void) { return "device"; }

char *surface_plugin_device_call(const char *operation, const char *payload) {
    if (!operation || !payload || strcmp(operation, "info") != 0)
        return strdup("{\"ok\":false,\"error\":\"Unknown device operation\"}");
    @autoreleasepool {
        NSData *input = [[NSString stringWithUTF8String:payload] dataUsingEncoding:NSUTF8StringEncoding];
        if (!input || ![NSJSONSerialization JSONObjectWithData:input options:0 error:NULL])
            return strdup("{\"ok\":false,\"error\":\"Invalid JSON payload\"}");
#if TARGET_OS_TV
        NSString *platform = @"tvos";
#else
        NSString *platform = @"ios";
#endif
#if defined(__arm64__) || defined(__aarch64__)
        NSString *architecture = @"aarch64";
#elif defined(__x86_64__)
        NSString *architecture = @"x86_64";
#else
        NSString *architecture = @"unknown";
#endif
        NSDictionary *result = @{@"ok": @YES, @"value": @{
            @"platform": platform, @"architecture": architecture, @"family": @"unix"
        }};
        NSData *json = [NSJSONSerialization dataWithJSONObject:result options:0 error:NULL];
        NSString *output = [[NSString alloc] initWithData:json encoding:NSUTF8StringEncoding];
        return output ? strdup(output.UTF8String) : NULL;
    }
}

void surface_plugin_device_free(char *response) { free(response); }
