// Synthetic generic-password items only. The executable does not link Security.
#ifdef GNUSTEP
typedef const void *CFDictionaryRef;
typedef int OSStatus;
#define CFBridgingRelease(value) ((__bridge_transfer id)(value))
#endif
#define SEC_NAME(name) ((__bridge CFTypeRef)@#name)
#define kSecClass SEC_NAME(class)
#define kSecClassGenericPassword SEC_NAME(password)
#define kSecAttrService SEC_NAME(service)
#define kSecAttrAccount SEC_NAME(account)
#define kSecUseAuthenticationUI SEC_NAME(ui)
#define kSecUseAuthenticationUIFail SEC_NAME(fail)
#define kSecValueData SEC_NAME(bytes)
#define kSecAttrAccessible SEC_NAME(access)
#define kSecAttrAccessibleWhenUnlockedThisDeviceOnly SEC_NAME(local)
#define kSecReturnData SEC_NAME(data)
#define kSecMatchLimit SEC_NAME(limit)
#define kSecMatchLimitOne SEC_NAME(one)
enum { errSecSuccess = 0, errSecDuplicateItem = -25299, errSecItemNotFound = -25300,
       errSecInteractionNotAllowed = -25308 };
static NSMutableDictionary *store;
static BOOL locked, collision, malformed, noData, raiseKeychain;
static unsigned keychainCalls;
static NSString *storeKey(CFDictionaryRef query) {
    ++keychainCalls;
    CHECK(currentQueue != mainQueue);
    NSDictionary *fields = (__bridge NSDictionary *)query;
    CHECK([fields[@"class"] isEqual:@"password"] && [fields[@"account"] length] && [fields[@"service"] length]);
#ifdef SURFACE_TEST_MACOS
    CHECK([fields[@"service"] hasSuffix:@".surface.secure-storage"]);
#else
    CHECK([fields[@"service"] isEqual:@"SurfacePHP.secure_storage"]);
#endif
    if (raiseKeychain) [NSException raise:@"Provider" format:@"Private item information"];
    return [NSString stringWithFormat:@"%@:%@", fields[@"service"], fields[@"account"]];
}
static OSStatus SecItemUpdate(CFDictionaryRef query, CFDictionaryRef values) {
    NSString *key = storeKey(query);
    CHECK([((__bridge NSDictionary *)query)[@"ui"] isEqual:@"fail"]);
    if (locked) return errSecInteractionNotAllowed;
    if (!store[key]) return errSecItemNotFound;
    store[key] = ((__bridge NSDictionary *)values)[@"bytes"];
    return errSecSuccess;
}
static OSStatus SecItemAdd(CFDictionaryRef query, CFTypeRef *result) {
    NSString *key = storeKey(query);
    NSDictionary *fields = (__bridge NSDictionary *)query;
    CHECK(!result && fields[@"bytes"]);
#ifndef SURFACE_TEST_MACOS
    CHECK([fields[@"access"] isEqual:@"local"]);
#endif
    if (locked) return errSecInteractionNotAllowed;
    if (collision) store[key] = [NSData data];
    if (store[key]) return errSecDuplicateItem;
    store[key] = fields[@"bytes"];
    return errSecSuccess;
}
static OSStatus SecItemCopyMatching(CFDictionaryRef query, CFTypeRef *result) {
    NSString *key = storeKey(query);
    NSDictionary *fields = (__bridge NSDictionary *)query;
    CHECK([fields[@"ui"] isEqual:@"fail"] && [fields[@"limit"] isEqual:@"one"] && [fields[@"data"] boolValue]);
    if (locked) return errSecInteractionNotAllowed;
    if (!store[key]) return errSecItemNotFound;
    id data = malformed ? @42 : store[key];
    *result = noData ? NULL : (__bridge_retained CFTypeRef)data;
    return errSecSuccess;
}
static OSStatus SecItemDelete(CFDictionaryRef query) {
    NSString *key = storeKey(query);
    CHECK([((__bridge NSDictionary *)query)[@"ui"] isEqual:@"fail"]);
    if (locked) return errSecInteractionNotAllowed;
    if (!store[key]) return errSecItemNotFound;
    [store removeObjectForKey:key];
    return errSecSuccess;
}
