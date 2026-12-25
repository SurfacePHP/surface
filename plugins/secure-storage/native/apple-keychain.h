#import <Security/Security.h>
#import <dispatch/dispatch.h>

typedef void (^SurfaceKeychainReply)(id, NSString *);

// Security.framework calls can block. Use a serial worker for ordering and
// let only the main queue consume the callback, including on timeout.
@interface SurfaceKeychainRequest : NSObject
@property(nonatomic, copy) SurfaceKeychainReply reply;
@property(atomic, copy) NSDictionary *arguments;
@property(atomic) BOOL closed;
- (void)finish:(id)value error:(NSString *)error;
@end

static NSMutableSet<SurfaceKeychainRequest *> *keychainRequests;

@implementation SurfaceKeychainRequest
+ (void)terminate:(NSNotification *)note {
    for (SurfaceKeychainRequest *job in keychainRequests.allObjects)
        [job finish:nil error:@"Secure storage host closed."];
}

- (void)finish:(id)value error:(NSString *)error {
    if (self.closed) return;
    self.closed = YES;
    SurfaceKeychainReply done = self.reply;
    self.reply = nil;
    self.arguments = nil;
    [keychainRequests removeObject:self];
    done(error ? nil : value, error);
}

- (id)perform:(NSString *)operation service:(NSString *)service error:(NSString **)error {
    NSDictionary *args = self.arguments;
    NSString *key = args[@"key"];
    if (![key isKindOfClass:NSString.class] || !key.length || key.length > 256) {
        *error = @"Invalid secure storage key.";
        return nil;
    }
    NSDictionary *query = @{(__bridge id)kSecClass: (__bridge id)kSecClassGenericPassword,
        (__bridge id)kSecAttrService: service, (__bridge id)kSecAttrAccount: key,
        (__bridge id)kSecUseAuthenticationUI: (__bridge id)kSecUseAuthenticationUIFail};
    OSStatus status;
    if ([operation isEqual:@"set"]) {
        NSString *value = args[@"value"];
        if (![value isKindOfClass:NSString.class] || value.length > 65536) {
            *error = @"Invalid secure storage value.";
            return nil;
        }
        NSData *data = [value dataUsingEncoding:NSUTF8StringEncoding];
        if (!data) { *error = @"Invalid secure storage text."; return nil; }
        NSDictionary *attributes = @{(__bridge id)kSecValueData: data};
        if (self.closed) return nil;
        status = SecItemUpdate((__bridge CFDictionaryRef)query, (__bridge CFDictionaryRef)attributes);
        if (status == errSecItemNotFound && !self.closed) {
            NSMutableDictionary *item = [query mutableCopy];
            [item removeObjectForKey:(__bridge id)kSecUseAuthenticationUI];
            [item addEntriesFromDictionary:attributes];
#ifdef SURFACE_MOBILE_KEYCHAIN
            item[(__bridge id)kSecAttrAccessible] = (__bridge id)kSecAttrAccessibleWhenUnlockedThisDeviceOnly;
#endif
            status = SecItemAdd((__bridge CFDictionaryRef)item, NULL);
            // Another process in the same access group may have created it.
            if (status == errSecDuplicateItem && !self.closed)
                status = SecItemUpdate((__bridge CFDictionaryRef)query, (__bridge CFDictionaryRef)attributes);
        }
    } else if ([operation isEqual:@"get"]) {
        NSMutableDictionary *search = [query mutableCopy];
        search[(__bridge id)kSecReturnData] = @YES;
        search[(__bridge id)kSecMatchLimit] = (__bridge id)kSecMatchLimitOne;
        CFTypeRef raw = NULL;
        status = SecItemCopyMatching((__bridge CFDictionaryRef)search, &raw);
        id data = CFBridgingRelease(raw);
        if (status == errSecItemNotFound) return nil;
        if (status == errSecSuccess) {
            NSString *value = [data isKindOfClass:NSData.class]
                ? [[NSString alloc] initWithData:data encoding:NSUTF8StringEncoding] : nil;
            if (!value) *error = @"Secure storage value cannot be decoded.";
            return value;
        }
    } else if ([operation isEqual:@"delete"]) {
        if (self.closed) return nil;
        status = SecItemDelete((__bridge CFDictionaryRef)query);
        if (status == errSecItemNotFound) return @YES;
    } else {
        *error = @"Unknown secure storage operation.";
        return nil;
    }
    if (status == errSecSuccess) return @YES;
    *error = @"Secure storage unavailable or access denied.";
    return nil;
}
@end

static void keychain(NSString *operation, NSDictionary *args, NSString *service, SurfaceKeychainReply reply) {
    static dispatch_queue_t queue;
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        queue = dispatch_queue_create("dev.surfacephp.secure-storage", DISPATCH_QUEUE_SERIAL);
        keychainRequests = [NSMutableSet new];
#if TARGET_OS_IOS
        [NSNotificationCenter.defaultCenter addObserver:SurfaceKeychainRequest.class selector:@selector(terminate:)
            name:UIApplicationWillTerminateNotification object:nil];
#endif
    });
    SurfaceKeychainRequest *job = [SurfaceKeychainRequest new];
    job.arguments = args;
    job.reply = reply;
    [keychainRequests addObject:job];
    __weak SurfaceKeychainRequest *owner = job;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 30 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        [owner finish:nil error:@"Secure storage request timed out."];
    });
    dispatch_async(queue, ^{
        @autoreleasepool {
            SurfaceKeychainRequest *task = owner;
            if (!task || task.closed) return;
            NSString *error = nil;
            id value = nil;
            @try { value = [task perform:operation service:service error:&error]; }
            @catch (NSException *exception) { error = @"Secure storage unavailable."; }
            if (task.closed) return;
            dispatch_async(dispatch_get_main_queue(), ^{ [owner finish:value error:error]; });
        }
    });
}
