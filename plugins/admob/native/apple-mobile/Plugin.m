#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#import <GoogleMobileAds/GoogleMobileAds.h>
#import <dispatch/dispatch.h>
#include <math.h>

static BOOL validUnit(NSString *unit) {
    if (![unit isKindOfClass:NSString.class] || unit.length != 38 || ![unit hasPrefix:@"ca-app-pub-"] ||
        [unit characterAtIndex:27] != '/') return NO;
    for (NSUInteger i = 11; i < unit.length; ++i) {
        if (i == 27) continue;
        unichar ch = [unit characterAtIndex:i];
        if (ch < '0' || ch > '9') return NO;
    }
    return YES;
}

@interface SurfaceAds : NSObject <GADBannerViewDelegate, GADFullScreenContentDelegate>
@property(nonatomic) BOOL ready, invalidReward;
@property(nonatomic) NSUInteger initialization, presentation;
@property(nonatomic, strong) GADBannerView *banner;
@property(nonatomic, copy) SurfaceCompletion starting, loading, presenting;
@property(nonatomic, strong) id<GADFullScreenPresentingAd> fullscreen;
@property(nonatomic, strong) NSDictionary *reward;
@end

@implementation SurfaceAds
- (instancetype)init {
    self = [super init];
    if (self) {
        [NSNotificationCenter.defaultCenter addObserver:self selector:@selector(stopped:)
            name:UIApplicationDidEnterBackgroundNotification object:nil];
        [NSNotificationCenter.defaultCenter addObserver:self selector:@selector(stopped:)
            name:UIApplicationWillTerminateNotification object:nil];
    }
    return self;
}
- (void)initialized:(NSUInteger)token error:(NSString *)error {
    if (self.initialization != token || !self.starting) return;
    SurfaceCompletion complete = self.starting;
    self.starting = nil;
    self.ready = !error;
    complete(error ? nil : @YES, error);
}
- (void)stopped:(NSNotification *)note {
    BOOL terminated = [note.name isEqual:UIApplicationWillTerminateNotification];
    if (terminated) {
        self.ready = NO;
        [self initialized:self.initialization error:@"Application stopped"];
    }
    // An already presented ad can suspend the host while following a link.
    if (self.presenting && (terminated || !self.fullscreen)) [self finish:@"Application stopped"];
    [self removeBanner:@"Application stopped"];
}
- (void)removeBanner:(NSString *)reason {
    self.banner.delegate = nil;
    [self.banner removeFromSuperview];
    self.banner = nil;
    SurfaceCompletion callback = self.loading;
    self.loading = nil;
    if (callback) callback(nil, reason);
}
- (void)bannerViewDidReceiveAd:(GADBannerView *)view {
    if (view != self.banner || !self.loading) return;
    SurfaceCompletion callback = self.loading;
    self.loading = nil;
    callback(@YES, nil);
}
- (void)bannerView:(GADBannerView *)view didFailToReceiveAdWithError:(NSError *)error {
    if (view == self.banner && self.loading) [self removeBanner:@"Banner load failed"];
}
- (void)finish:(NSString *)error {
    SurfaceCompletion callback = self.presenting;
    if (!error && self.invalidReward) error = @"Invalid ad reward";
    id outcome = self.reward ?: (id)@YES;
    self.presenting = nil;
    self.fullscreen.fullScreenContentDelegate = nil;
    self.fullscreen = nil;
    self.reward = nil;
    self.invalidReward = NO;
    if (callback) callback(error ? nil : outcome, error);
}
- (void)adDidDismissFullScreenContent:(id<GADFullScreenPresentingAd>)ad {
    dispatch_async(dispatch_get_main_queue(), ^{
        if (ad && ad == self.fullscreen) [self finish:nil];
    });
}
- (void)ad:(id<GADFullScreenPresentingAd>)ad didFailToPresentFullScreenContentWithError:(NSError *)error {
    dispatch_async(dispatch_get_main_queue(), ^{
        if (ad && ad == self.fullscreen) [self finish:@"Fullscreen presentation failed"];
    });
}
- (UIViewController *)presenter {
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) return nil;
    UIViewController *host = surface_apple_presenter();
    return host.isBeingDismissed ? nil : host;
}
- (void)earned:(NSUInteger)token {
    if (token != self.presentation || !self.fullscreen || !self.reward || self.invalidReward ||
        [self.reward[@"earned"] boolValue]) return;
    @try {
        GADAdReward *reward = ((GADRewardedAd *)self.fullscreen).adReward;
        NSString *type = [reward.type copy];
        NSDecimalNumber *amount = reward.amount;
        if ([type isKindOfClass:NSString.class] &&
            [type stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length &&
            [type rangeOfString:@"\0"].location == NSNotFound && [amount isKindOfClass:NSDecimalNumber.class] &&
            isfinite(amount.doubleValue) && amount.doubleValue > 0) {
            self.reward = @{@"earned":@YES, @"type":type, @"amount":amount};
            return;
        }
    } @catch (NSException *exception) {
        // Bad provider data must not produce an earned reward.
    }
    self.invalidReward = YES;
}
- (void)loaded:(id<GADFullScreenPresentingAd>)ad error:(NSError *)error token:(NSUInteger)token {
    if (self.presentation != token || !self.presenting || self.fullscreen) return;
    if (!ad || error) { [self finish:@"Fullscreen ad load failed"]; return; }
    UIViewController *host = self.presenter;
    if (!host) { [self finish:@"No foreground presenter"]; return; }
    @try {
        BOOL canShow = self.reward ? [(GADRewardedAd *)ad canPresentFromRootViewController:host error:NULL]
                                   : [(GADInterstitialAd *)ad canPresentFromRootViewController:host error:NULL];
        if (!canShow) { [self finish:@"Cannot present fullscreen ad"]; return; }
        self.fullscreen = ad;
        ad.fullScreenContentDelegate = self;
        dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 225 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
            if (self.presentation == token && self.fullscreen) [self finish:@"Fullscreen ad timed out"];
        });
        if (self.reward) {
            [(GADRewardedAd *)ad presentFromRootViewController:host userDidEarnRewardHandler:^{
                dispatch_async(dispatch_get_main_queue(), ^{ [self earned:token]; });
            }];
        } else [(GADInterstitialAd *)ad presentFromRootViewController:host];
    } @catch (NSException *exception) {
        [self finish:@"Cannot present fullscreen ad"];
    }
}
- (void)showBanner:(NSString *)unit host:(UIViewController *)host reply:(SurfaceCompletion)done {
    [self removeBanner:@"Banner replaced"];
    self.loading = done;
    @try {
        GADBannerView *view = [[GADBannerView alloc] initWithAdSize:GADAdSizeBanner];
        if (!view) { [self removeBanner:@"Cannot create banner"]; return; }
        self.banner = view;
        view.adUnitID = unit;
        view.rootViewController = host;
        view.delegate = self;
        __weak GADBannerView *pending = view;
        dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 45 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
            if (pending && self.banner == pending && self.loading) [self removeBanner:@"Banner load timed out"];
        });
        view.translatesAutoresizingMaskIntoConstraints = NO;
        [host.view addSubview:view];
        [NSLayoutConstraint activateConstraints:@[
            [view.centerXAnchor constraintEqualToAnchor:host.view.centerXAnchor],
            [view.bottomAnchor constraintEqualToAnchor:host.view.safeAreaLayoutGuide.bottomAnchor]
        ]];
        [view loadRequest:[GADRequest request]];
    } @catch (NSException *exception) {
        [self removeBanner:@"Cannot load banner"];
    }
}
- (void)call:(NSString *)op payload:(NSDictionary *)args done:(SurfaceCompletion)done {
    if ([op isEqualToString:@"initialize"]) {
        if (self.ready) { done(@YES, nil); return; }
        if (self.starting) { done(nil, @"AdMob initialization in progress"); return; }
        self.starting = done;
        NSUInteger token = ++self.initialization;
        dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 45 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
            [self initialized:token error:@"AdMob initialization timed out"];
        });
        @try {
            GADMobileAds *sdk = GADMobileAds.sharedInstance;
            if (!sdk) { [self initialized:token error:@"AdMob initialization failed"]; return; }
            [sdk startWithCompletionHandler:^(GADInitializationStatus *status) {
                dispatch_async(dispatch_get_main_queue(), ^{
                    [self initialized:token error:status ? nil : @"AdMob initialization failed"];
                });
            }];
        } @catch (NSException *exception) {
            [self initialized:token error:@"AdMob initialization failed"];
        }
        return;
    }
    if ([op isEqualToString:@"hideBanner"]) {
        [self removeBanner:@"Banner dismissed before loading"];
        done(@YES, nil);
        return;
    }
    if (!self.ready) { done(nil, @"Initialize AdMob first"); return; }
    NSString *demo = @{@"banner":@"2934735716", @"interstitial":@"4411468910", @"rewarded":@"1712485313"}[op];
    if (!demo) { done(nil, @"Unknown AdMob operation"); return; }
    NSString *unit = args[@"unit"] ?: [@"ca-app-pub-3940256099942544/" stringByAppendingString:demo];
    if (!validUnit(unit)) { done(nil, @"Invalid AdMob unit ID"); return; }
    UIViewController *host = self.presenter;
    if (!host) { done(nil, @"No foreground presenter"); return; }
    if ([op isEqualToString:@"banner"]) {
        [self showBanner:unit host:host reply:done];
        return;
    }
    if (self.presenting) { done(nil, @"A fullscreen ad is already pending"); return; }
    NSUInteger token = ++self.presentation;
    self.presenting = done;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 45 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        if (self.presentation == token && self.presenting && !self.fullscreen) [self finish:@"Fullscreen ad timed out"];
    });
    @try {
        if ([op isEqualToString:@"rewarded"]) {
            self.reward = @{@"earned":@NO};
            [GADRewardedAd loadWithAdUnitID:unit request:nil completionHandler:^(GADRewardedAd *ad, NSError *error) {
                dispatch_async(dispatch_get_main_queue(), ^{ [self loaded:ad error:error token:token]; });
            }];
        } else {
            [GADInterstitialAd loadWithAdUnitID:unit request:nil completionHandler:^(GADInterstitialAd *ad, NSError *error) {
                dispatch_async(dispatch_get_main_queue(), ^{ [self loaded:ad error:error token:token]; });
            }];
        }
    } @catch (NSException *exception) {
        [self finish:@"Cannot load fullscreen ad"];
    }
}
@end
#endif

SURFACE_APPLE_PLUGIN(admob, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    static SurfaceAds *ads;
    if (!ads) ads = [SurfaceAds new];
    [ads call:op payload:args done:done];
#else
    done(nil, @"AdMob unavailable on tvOS");
#endif
})
