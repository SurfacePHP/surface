#import <Foundation/Foundation.h>
typedef NSString *AVMediaType;
typedef NSInteger AVAuthorizationStatus;
enum {
    AVAuthorizationStatusNotDetermined, AVAuthorizationStatusRestricted,
    AVAuthorizationStatusDenied, AVAuthorizationStatusAuthorized,
};
#define AVMediaTypeVideo @"video"
#define AVMediaTypeAudio @"audio"
typedef void (^CaptureAccess)(BOOL);
static AVAuthorizationStatus videoStatus, audioStatus;
static AVMediaType requestedType;
static unsigned capturePrompts;
static CaptureAccess captureAccess;
static BOOL raisePrompt;
@interface AVCaptureDevice : NSObject
@end
static AVCaptureDevice *captureDevice;
@implementation AVCaptureDevice
+ (instancetype)defaultDeviceWithMediaType:(AVMediaType)type {
    CHECK([type isEqual:AVMediaTypeVideo]);
    return captureDevice;
}
+ (AVAuthorizationStatus)authorizationStatusForMediaType:(AVMediaType)type {
    CHECK([type isEqual:AVMediaTypeVideo] || [type isEqual:AVMediaTypeAudio]);
    return [type isEqual:AVMediaTypeVideo] ? videoStatus : audioStatus;
}
+ (void)requestAccessForMediaType:(AVMediaType)type completionHandler:(CaptureAccess)reply {
    CHECK(currentQueue == mainQueue);
    if (raisePrompt) [NSException raise:@"Prompt" format:@"Permission unavailable"];
    ++capturePrompts;
    requestedType = type;
    captureAccess = reply;
}
@end

#ifdef SURFACE_TEST_QR_SCANNER
#import "Scanner.h"
#endif
#ifdef SURFACE_TEST_TEXT_TO_SPEECH
#import "Speech.h"
#endif
