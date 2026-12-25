// Run one signed plugin in a fresh process. The worker calls the same C
// functions as PHP; the main run loop remains available for native callbacks.
#import <Foundation/Foundation.h>
#import <dispatch/dispatch.h>
#include <dlfcn.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

static char *(*invoke)(const char *, const char *);
static void (*releaseResult)(char *);
static void (*shutdownPlugin)(void);
static unsigned operations, replies;
static NSMutableSet<NSString *> *handles;

static void check(BOOL ok, NSString *message) {
    if (!ok) [NSException raise:@"ProbeFailed" format:@"%@", message];
}

static BOOL isBoolean(id value) {
    return [value isKindOfClass:NSNumber.class] && CFGetTypeID((__bridge CFTypeRef)value) == CFBooleanGetTypeID();
}

static NSDictionary *raw(const char *op, const char *payload) {
    char *result = invoke(op, payload);
    check(result != NULL, @"missing reply");
    NSData *data = [NSData dataWithBytes:result length:strlen(result)];
    releaseResult(result);
    ++replies;
    NSDictionary *reply = [NSJSONSerialization JSONObjectWithData:data options:0 error:NULL];
    check([reply isKindOfClass:NSDictionary.class] && reply.count == 2 &&
          isBoolean(reply[@"ok"]), @"invalid reply envelope");
    if ([reply[@"ok"] boolValue]) check(reply[@"value"] != nil, @"missing value");
    else check([reply[@"error"] isKindOfClass:NSString.class] && [reply[@"error"] length], @"missing error");
    return reply;
}

static NSDictionary *call(NSString *op, NSDictionary *args) {
    NSData *body = [NSJSONSerialization dataWithJSONObject:args options:0 error:NULL];
    NSString *payload = [[NSString alloc] initWithData:body encoding:NSUTF8StringEncoding];
    return raw(op.UTF8String, payload.UTF8String);
}

static id request(NSString *op, NSDictionary *args, NSString *expectedError) {
    ++operations;
    NSDictionary *reply = call(op, args);
    id pending = reply[@"value"];
    if ([pending isKindOfClass:NSDictionary.class] && pending[@"request"]) {
        NSString *token = pending[@"request"];
        check([token isKindOfClass:NSString.class] && token.length && ![handles containsObject:token], @"bad handle");
        [handles addObject:token];
        check(![call(@"poll", @{@"request":@"missing"})[@"ok"] boolValue], @"unknown handle accepted");
        NSTimeInterval deadline = NSProcessInfo.processInfo.systemUptime + 35;
        for (;;) {
            reply = call(@"poll", pending);
            if (![reply[@"ok"] boolValue]) break;
            NSDictionary *state = reply[@"value"];
            check([state isKindOfClass:NSDictionary.class] && isBoolean(state[@"done"]),
                  @"invalid poll envelope");
            if ([state[@"done"] boolValue]) {
                check(state[@"value"] != nil, @"completed without a value");
                reply = @{@"ok":@YES, @"value":state[@"value"]};
                break;
            }
            check(NSProcessInfo.processInfo.systemUptime < deadline, @"callback deadline");
            [NSThread sleepForTimeInterval:0.02];
        }
        NSDictionary *twice = call(@"poll", pending);
        check(![twice[@"ok"] boolValue] && ![twice isEqual:reply], @"request was lost or consumed twice");
    }
    if (expectedError) {
        NSString *error = reply[@"error"];
        check(error.length && (!expectedError.length || [error containsString:expectedError]) &&
              ![error containsString:@"timed out"] && ![error containsString:@"busy"] &&
              ![error hasPrefix:@"Native operation failed"], [@"unexpected error for " stringByAppendingString:op]);
    } else check([reply[@"ok"] boolValue], [@"failed operation: " stringByAppendingString:op]);
    return reply[@"value"];
}

static void test(NSString *name, NSString *stage) {
    handles = [NSMutableSet new];
    check(![raw("unknown", "{")[@"ok"] boolValue], @"invalid JSON accepted");
    request(@"unknown", @{}, @"");
    request(@"unknown", @{}, @"");
    if ([name isEqual:@"network"]) {
        for (int i = 0; i < 2; ++i) {
            NSDictionary *status = request(@"status", @{}, nil);
            check(isBoolean(status[@"connected"]) && isBoolean(status[@"expensive"]) &&
                  [status[@"transports"] isKindOfClass:NSArray.class] &&
                  status[@"internet"] == NSNull.null && status[@"validated"] == NSNull.null, @"network status");
        }
    } else if ([name isEqual:@"biometrics"] || [name isEqual:@"camera"]) {
        check(isBoolean(request(@"isAvailable", @{}, nil)), @"availability");
        if ([name isEqual:@"biometrics"]) request(@"authenticate", @{@"title":@"   "}, @"Invalid");
        else request(@"capture", @{@"fullResolution":@7}, @"Invalid");
    } else if ([name isEqual:@"permissions"]) {
        NSDictionary *status = request(@"status", @{@"permission":@"camera"}, nil);
        check([status[@"permission"] isEqual:@"camera"] && isBoolean(status[@"granted"]) &&
              isBoolean(status[@"shouldShowRationale"]) && ![status[@"shouldShowRationale"] boolValue],
              @"camera permission status");
    } else if ([name isEqual:@"location"]) {
        request(@"current", @{}, @"Missing location usage description");
    } else if ([name isEqual:@"files"]) {
        request(@"pickMany", @{@"limit":@17, @"mimeType":@"*/*"}, @"Invalid document limit");
    } else if ([name isEqual:@"clipboard"]) {
        request(@"writeText", @{@"text":@123}, @"Invalid clipboard text");
    } else if ([name isEqual:@"notifications"]) {
        request(@"show", @{@"title":@"", @"body":@"synthetic"}, @"Invalid");
    } else if ([name isEqual:@"share"]) {
        request(@"chooseFiles", @{@"paths":@[]}, @"Expected");
    } else if ([name isEqual:@"haptics"]) {
        request(@"pattern", @{}, @"unsupported");
        request(@"vibrate", @{}, @"unsupported");
    } else if ([name isEqual:@"secure_storage"]) {
        request(@"set", @{@"key":@"", @"value":@"synthetic"}, @"Invalid secure storage key");
        NSDictionary *entry = @{@"key":@"probe Ω", @"value":@"synthetic Ω"};
        if ([stage isEqual:@"create"]) {
            check(request(@"get", entry, nil) == NSNull.null, @"expected new service");
            check([request(@"set", entry, nil) isEqual:@YES], @"keychain set");
        } else if ([stage isEqual:@"read"]) {
            check([request(@"get", entry, nil) isEqual:entry[@"value"]], @"keychain restart");
        } else if ([stage isEqual:@"isolated"]) {
            check(request(@"get", entry, nil) == NSNull.null, @"keychain isolation");
        } else if ([stage isEqual:@"cleanup"]) {
            check([request(@"delete", entry, nil) isEqual:@YES], @"keychain delete");
            check([request(@"delete", entry, nil) isEqual:@YES], @"keychain repeated delete");
            check(request(@"get", entry, nil) == NSNull.null, @"keychain cleanup");
        }
    } else check(NO, @"unknown test package");
    if (shutdownPlugin) {
        shutdownPlugin();
        shutdownPlugin();
        dispatch_sync(dispatch_get_main_queue(), ^{});
    }
    check(handles.count >= 2, @"async ABI was not used");
    printf("PASS %u operations, %lu handles, %u replies freed\n", operations, (unsigned long)handles.count, replies);
}

int main(int argc, char **argv) {
    if (argc != 4) return 2;
    @autoreleasepool {
        void *lib = dlopen(argv[1], RTLD_NOW | RTLD_LOCAL);
        if (!lib) { fprintf(stderr, "%s\n", dlerror()); return 1; }
        const char *(*identifier)(void) = dlsym(lib, "surface_plugin_id");
        uint32_t (*abi)(void) = dlsym(lib, "surface_plugin_abi_version");
        invoke = dlsym(lib, "surface_plugin_call");
        releaseResult = dlsym(lib, "surface_plugin_free");
        shutdownPlugin = dlsym(lib, "surface_plugin_shutdown");
        if (!identifier || !abi || !invoke || !releaseResult || abi() != 1 || strcmp(identifier(), argv[2])) return 1;
        NSString *name = [NSString stringWithUTF8String:argv[2]];
        NSString *stage = [NSString stringWithUTF8String:argv[3]];
        dispatch_async(dispatch_get_global_queue(QOS_CLASS_DEFAULT, 0), ^{
            @autoreleasepool {
                @try { test(name, stage); }
                @catch (NSException *failure) {
                    fprintf(stderr, "%s\n", failure.reason.UTF8String);
                    exit(1);
                }
                exit(0);
            }
        });
        [[NSRunLoop mainRunLoop] addPort:[NSMachPort port] forMode:NSDefaultRunLoopMode];
        [[NSRunLoop mainRunLoop] run];
    }
    return 1;
}
