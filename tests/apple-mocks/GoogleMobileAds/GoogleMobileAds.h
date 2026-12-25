// Inert iOS provider, using the Objective-C API of Google Mobile Ads 13.13.
// No SDK is linked and no advertising request or reward is sent.
#import <dispatch/dispatch.h>
@interface GADInitializationStatus : NSObject
@end
@implementation GADInitializationStatus
@end
@interface GADRequest : NSObject
@end
@implementation GADRequest
+ (instancetype)request { return [self new]; }
@end
typedef void (^Initialized)(GADInitializationStatus *);
static Initialized initialized;
static BOOL failInit, failBanner, missingBanner, failLoad, failPresent, cannotPresent;
static unsigned starts, loads, shows;
@interface GADMobileAds : NSObject
@end
@implementation GADMobileAds
+ (instancetype)sharedInstance { return [self new]; }
- (void)startWithCompletionHandler:(Initialized)finished {
    CHECK(currentQueue == mainQueue && finished);
    ++starts;
    if (failInit) [NSException raise:@"Start" format:@"Private initialization detail"];
    initialized = finished;
}
@end
@class GADBannerView;
@protocol GADBannerViewDelegate <NSObject>
- (void)bannerViewDidReceiveAd:(GADBannerView *)view;
- (void)bannerView:(GADBannerView *)view didFailToReceiveAdWithError:(NSError *)error;
@end
enum { GADAdSizeBanner = 1 };
@interface GADBannerView : UIView
@property(nonatomic, copy) NSString *adUnitID;
@property(nonatomic, weak) id<GADBannerViewDelegate> delegate;
@property(nonatomic, weak) UIViewController *rootViewController;
@property(nonatomic) unsigned removals;
@end
@implementation GADBannerView
- (instancetype)initWithAdSize:(NSInteger)size {
    CHECK(currentQueue == mainQueue && size == GADAdSizeBanner);
    return missingBanner ? nil : [super init];
}
- (void)removeFromSuperview {
    ++self.removals;
    CHECK(currentQueue == mainQueue && self.removals == 1);
    if (self.rootViewController.view.child == self) self.rootViewController.view.child = nil;
}
- (void)loadRequest:(GADRequest *)request {
    CHECK(currentQueue == mainQueue && self.delegate && self.rootViewController == testWindow &&
        self.rootViewController.view.child == self && request);
    ++loads;
    if (failBanner) [NSException raise:@"Banner" format:@"Private banner detail"];
}
@end

@protocol GADFullScreenContentDelegate;
@protocol GADFullScreenPresentingAd <NSObject>
@property(nonatomic, weak) id<GADFullScreenContentDelegate> fullScreenContentDelegate;
@end
@protocol GADFullScreenContentDelegate <NSObject>
- (void)adDidDismissFullScreenContent:(id<GADFullScreenPresentingAd>)ad;
- (void)ad:(id<GADFullScreenPresentingAd>)ad didFailToPresentFullScreenContentWithError:(NSError *)error;
@end
@interface GADAdReward : NSObject
@property(nonatomic, copy) NSString *type;
@property(nonatomic, strong) NSDecimalNumber *amount;
@end
@implementation GADAdReward
@end

@interface FixtureAd : NSObject <GADFullScreenPresentingAd>
@property(nonatomic, weak) id<GADFullScreenContentDelegate> fullScreenContentDelegate;
@property(nonatomic) BOOL presented;
@end
@implementation FixtureAd
- (BOOL)canPresentFromRootViewController:(UIViewController *)host error:(NSError **)error {
    CHECK(currentQueue == mainQueue && host == testWindow);
    return !cannotPresent;
}
- (void)show:(UIViewController *)host {
    CHECK(currentQueue == mainQueue && !self.presented && !cannotPresent && host == testWindow &&
          self.fullScreenContentDelegate && UIApplication.sharedApplication.applicationState == UIApplicationStateActive);
    if (failPresent) [NSException raise:@"Presentation" format:@"Private ad details"];
    ++shows;
    self.presented = YES;
}
@end
@class GADRewardedAd, GADInterstitialAd;
typedef void (^LoadedReward)(GADRewardedAd *, NSError *);
typedef void (^LoadedAd)(GADInterstitialAd *, NSError *);
static LoadedReward loadedReward;
static LoadedAd loadedAd;
static NSString *unitID;
static void loadAd(NSString *unit) {
    CHECK(currentQueue == mainQueue && unit.length);
    if (failLoad) [NSException raise:@"Load" format:@"Private load details"];
    unitID = unit;
    ++loads;
}
@interface GADRewardedAd : FixtureAd
@property(nonatomic, strong) GADAdReward *adReward;
@property(nonatomic, copy) Task earn;
@end
@implementation GADRewardedAd
+ (void)loadWithAdUnitID:(NSString *)unit request:(GADRequest *)request completionHandler:(LoadedReward)finish {
    loadAd(unit);
    loadedReward = finish;
}
- (void)presentFromRootViewController:(UIViewController *)host userDidEarnRewardHandler:(Task)handler {
    [self show:host];
    self.earn = handler;
}
@end
@interface GADInterstitialAd : FixtureAd
@end
@implementation GADInterstitialAd
+ (void)loadWithAdUnitID:(NSString *)unit request:(GADRequest *)request completionHandler:(LoadedAd)finish {
    loadAd(unit);
    loadedAd = finish;
}
- (void)presentFromRootViewController:(UIViewController *)host { [self show:host]; }
@end
