#import <LocalAuthentication/LocalAuthentication.h>
#import <TargetConditionals.h>
#import <dispatch/dispatch.h>

typedef void (^BiometricReply)(id value, NSString *error);
static LAContext *activeContext;
static BiometricReply pendingBiometric;

static void finishBiometric(LAContext *context, id value, NSString *error) {
    if (!context || activeContext != context || !pendingBiometric) return;
    BiometricReply done = pendingBiometric;
    pendingBiometric = nil;
    activeContext = nil;
    @try { [context invalidate]; }
    @catch (NSException *exception) {
        done(nil, @"Cannot close biometric authentication");
        return;
    }
    done(value, error);
}

static void cancelBiometric(void) {
    finishBiometric(activeContext, @NO, nil);
}

// The mobile host and macOS submit() both invoke this on the main queue.
static LAContext *availableBiometrics(LAPolicy policy) {
    @try {
        LAContext *context = [LAContext new];
        return [context canEvaluatePolicy:policy error:NULL] ? context : nil;
    } @catch (NSException *exception) {
        return nil;
    }
}

static void authenticateBiometrics(NSString *op, NSDictionary *args, BiometricReply done) {
    LAPolicy policy = LAPolicyDeviceOwnerAuthenticationWithBiometrics;
    if ([op isEqualToString:@"isAvailable"]) {
        done(availableBiometrics(policy) ? @YES : @NO, nil);
        return;
    }
    NSString *title = args[@"title"];
    if (![op isEqualToString:@"authenticate"] || ![title isKindOfClass:NSString.class] ||
        ![title stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length ||
        [title rangeOfString:@"\0"].location != NSNotFound) {
        done(nil, @"Invalid biometric operation or title");
        return;
    }
#if TARGET_OS_IOS
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        done(nil, @"Biometric authentication requires an active app"); return;
    }
#endif
    if (activeContext) { done(nil, @"Biometric authentication is already in progress"); return; }
    LAContext *context = availableBiometrics(policy);
    if (!context) {
        done(nil, @"Biometric authentication unavailable"); return;
    }
#if TARGET_OS_IOS
    NSString *purpose = [NSBundle.mainBundle objectForInfoDictionaryKey:@"NSFaceIDUsageDescription"];
    if (context.biometryType == LABiometryTypeFaceID && (![purpose isKindOfClass:NSString.class] ||
            ![purpose stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length)) {
        done(nil, @"NSFaceIDUsageDescription is required"); return;
    }
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        for (NSString *name in @[UIApplicationDidEnterBackgroundNotification, UIApplicationWillTerminateNotification])
            [NSNotificationCenter.defaultCenter addObserverForName:name object:nil queue:nil
                usingBlock:^(NSNotification *note) { cancelBiometric(); }];
    });
#endif
    activeContext = context;
    pendingBiometric = done;
    __weak LAContext *owner = context;
    BiometricReply finish = ^(id value, NSString *message) {
        finishBiometric(owner, value, message);
    };
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 60 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        finish(nil, @"Biometric authentication timed out");
    });
    @try {
        context.localizedFallbackTitle = @"";
        [context evaluatePolicy:policy localizedReason:title reply:^(BOOL authenticated, NSError *error) {
            dispatch_async(dispatch_get_main_queue(), ^{
                if (authenticated && !error) finish(@YES, nil);
                else if (error.code == LAErrorUserCancel || error.code == LAErrorSystemCancel ||
                         error.code == LAErrorAppCancel || error.code == LAErrorUserFallback) finish(@NO, nil);
                else finish(nil, @"Biometric authentication failed");
            });
        }];
    } @catch (NSException *exception) {
        finish(nil, @"Cannot start biometric authentication");
    }
}
