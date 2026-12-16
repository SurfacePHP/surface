#import "SurfaceApplePlugin.h"
#import <GoogleMobileAds/GoogleMobileAds.h>

@interface SurfaceAds : NSObject <GADBannerViewDelegate, GADFullScreenContentDelegate>
@property(nonatomic) BOOL ready, starting;
@property(nonatomic, strong) GADBannerView *banner;
@property(nonatomic, copy) SurfaceCompletion loading, presenting;
@property(nonatomic, strong) id<GADFullScreenPresentingAd> fullscreen;
@property(nonatomic, strong) NSDictionary *reward;
@end

@implementation SurfaceAds
- (void)removeBanner:(NSString *)reason {
    self.banner.delegate = nil;
    [self.banner removeFromSuperview];
    self.banner = nil;
    if (self.loading) self.loading(nil, reason);
    self.loading = nil;
}
- (void)bannerViewDidReceiveAd:(GADBannerView *)view {
    if (view != self.banner || !self.loading) return;
    self.loading(@YES, nil);
    self.loading = nil;
}
- (void)bannerView:(GADBannerView *)view didFailToReceiveAdWithError:(NSError *)error {
    if (view == self.banner && self.loading) [self removeBanner:error.localizedDescription];
}
- (void)finish:(NSString *)error {
    if (self.presenting) self.presenting(self.reward ?: (id)@YES, error);
    self.presenting = nil;
    self.fullscreen = nil;
    self.reward = nil;
}
- (void)adDidDismissFullScreenContent:(id<GADFullScreenPresentingAd>)ad {
    if (ad == self.fullscreen) [self finish:nil];
}
- (void)ad:(id<GADFullScreenPresentingAd>)ad didFailToPresentFullScreenContentWithError:(NSError *)error {
    if (ad == self.fullscreen) [self finish:error.localizedDescription];
}
- (UIViewController *)prepare:(id<GADFullScreenPresentingAd>)ad error:(NSError *)error {
    UIViewController *host = surface_apple_presenter();
    if (!ad || !host) {
        [self finish:error.localizedDescription ?: @"No foreground presenter"];
        return nil;
    }
    self.fullscreen = ad;
    ad.fullScreenContentDelegate = self;
    return host;
}
- (void)call:(NSString *)op payload:(NSDictionary *)args done:(SurfaceCompletion)done {
    if ([op isEqualToString:@"initialize"]) {
        if (self.ready) { done(@YES, nil); return; }
        if (self.starting) { done(nil, @"AdMob initialization in progress"); return; }
        self.starting = YES;
        [GADMobileAds.sharedInstance startWithCompletionHandler:^(GADInitializationStatus *status) {
            self.starting = NO;
            self.ready = YES;
            done(@YES, nil);
        }];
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
    if (![unit isKindOfClass:NSString.class] ||
        ![[NSPredicate predicateWithFormat:@"SELF MATCHES %@", @"ca-app-pub-[0-9]{16}/[0-9]{10}"] evaluateWithObject:unit]) {
        done(nil, @"Invalid AdMob unit ID"); return;
    }
    if ([op isEqualToString:@"banner"]) {
        UIViewController *host = surface_apple_presenter();
        if (!host) { done(nil, @"No foreground presenter"); return; }
        [self removeBanner:@"Banner replaced"];
        GADBannerView *view = [[GADBannerView alloc] initWithAdSize:GADAdSizeBanner];
        self.banner = view;
        self.loading = done;
        view.adUnitID = unit;
        view.rootViewController = host;
        view.delegate = self;
        view.translatesAutoresizingMaskIntoConstraints = NO;
        [host.view addSubview:view];
        [NSLayoutConstraint activateConstraints:@[
            [view.centerXAnchor constraintEqualToAnchor:host.view.centerXAnchor],
            [view.bottomAnchor constraintEqualToAnchor:host.view.safeAreaLayoutGuide.bottomAnchor]
        ]];
        [view loadRequest:[GADRequest request]];
        return;
    }
    if (self.presenting) { done(nil, @"A fullscreen ad is already pending"); return; }
    self.presenting = done;
    if ([op isEqualToString:@"rewarded"]) {
        self.reward = @{@"earned":@NO};
        [GADRewardedAd loadWithAdUnitID:unit request:nil completionHandler:^(GADRewardedAd *ad, NSError *error) {
            UIViewController *host = [self prepare:ad error:error];
            if (!host) return;
            GADAdReward *reward = ad.adReward;
            [ad presentFromRootViewController:host userDidEarnRewardHandler:^{
                self.reward = @{@"earned":@YES, @"type":reward.type, @"amount":reward.amount};
            }];
        }];
    } else {
        [GADInterstitialAd loadWithAdUnitID:unit request:nil completionHandler:^(GADInterstitialAd *ad, NSError *error) {
            UIViewController *host = [self prepare:ad error:error];
            if (host) [ad presentFromRootViewController:host];
        }];
    }
}
@end

SURFACE_APPLE_PLUGIN(admob, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    static SurfaceAds *ads;
    if (!ads) ads = [SurfaceAds new];
    [ads call:op payload:args done:done];
})
