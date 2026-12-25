typedef NSInteger LAPolicy;
enum { LAPolicyDeviceOwnerAuthenticationWithBiometrics = 1, LABiometryTypeFaceID = 2 };
enum { LAErrorAuthenticationFailed = -1, LAErrorUserCancel = -2, LAErrorUserFallback = -3,
       LAErrorSystemCancel = -4, LAErrorBiometryNotAvailable = -6, LAErrorBiometryNotEnrolled = -7,
       LAErrorBiometryLockout = -8, LAErrorAppCancel = -9 };
typedef void (^Authentication)(BOOL, NSError *);
@interface LAContext : NSObject
@property(nonatomic, copy) NSString *localizedFallbackTitle;
@property(nonatomic, copy) NSString *reason;
@property(nonatomic) int invalidations;
@property(nonatomic, copy) Authentication reply;
@end
static BOOL enabled, face;
static BOOL failAvailability, failEvaluation, failInvalidate;
static LAContext *active;
@implementation LAContext
- (BOOL)canEvaluatePolicy:(NSInteger)kind error:(NSError **)error {
    CHECK(kind == LAPolicyDeviceOwnerAuthenticationWithBiometrics);
    if (failAvailability) [NSException raise:@"Service" format:@"No provider"];
    if (!enabled && error) *error = problem(1);
    return enabled;
}
- (NSInteger)biometryType { return face ? LABiometryTypeFaceID : 1; }
- (void)evaluatePolicy:(NSInteger)kind localizedReason:(NSString *)reason reply:(Authentication)callback {
    CHECK(kind == LAPolicyDeviceOwnerAuthenticationWithBiometrics && enabled);
    CHECK([self.localizedFallbackTitle isEqual:@""]);
    self.reason = reason;
    self.reply = callback;
    active = self;
    if (failEvaluation) [NSException raise:@"Service" format:@"No prompt"];
}
- (void)invalidate {
    CHECK(++self.invalidations == 1);
    self.reply = nil;
    if (failInvalidate) [NSException raise:@"Service" format:@"Cannot invalidate"];
}
@end
