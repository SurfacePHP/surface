#import <Foundation/Foundation.h>
#import <dispatch/dispatch.h>
#include <stdint.h>
#include <stdlib.h>
#include <string.h>

static NSDictionary *success(id value) {
    return @{@"ok": @YES, @"value": value ?: NSNull.null};
}

static NSDictionary *failure(NSString *message) {
    return @{@"ok": @NO, @"error": message};
}

static NSString *text(NSDictionary *payload, NSString *key) {
    id value = payload[key];
    return [value isKindOfClass:NSString.class] ? value : nil;
}

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload);

__attribute__((visibility("default"))) uint32_t surface_plugin_abi_version(void) {
    return 1;
}

__attribute__((visibility("default"))) const char *surface_plugin_id(void) {
    return PLUGIN_ID;
}

__attribute__((visibility("default"))) char *surface_plugin_call(const char *operation, const char *payload) {
    @autoreleasepool {
        @try {
            NSString *name = operation ? [NSString stringWithUTF8String:operation] : nil;
            NSData *data = payload ? [NSData dataWithBytes:payload length:strlen(payload)] : nil;
            id input = data ? [NSJSONSerialization JSONObjectWithData:data options:0 error:NULL] : nil;
            // PHP serializes an empty argument array as [].
            if ([input isKindOfClass:NSArray.class] && [input count] == 0) input = @{};
            NSDictionary *result = name && [input isKindOfClass:NSDictionary.class]
                ? dispatch(name, input) : failure(@"Invalid operation or JSON payload.");
            NSData *json = [NSJSONSerialization dataWithJSONObject:result options:0 error:NULL];
            NSString *encoded = json ? [[NSString alloc] initWithData:json encoding:NSUTF8StringEncoding] : nil;
            if (encoded) return strdup(encoded.UTF8String);
        } @catch (NSException *exception) {
            // Do not disclose payload contents in native exceptions.
        }
        return strdup("{\"ok\":false,\"error\":\"Native operation failed.\"}");
    }
}

__attribute__((visibility("default"))) void surface_plugin_free(char *result) {
    free(result);
}
