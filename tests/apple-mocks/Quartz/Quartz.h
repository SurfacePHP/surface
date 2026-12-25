#import <AppKit/AppKit.h>
#define IKPictureTakerAllowsFileChoosingKey @"allowFiles"
#define IKPictureTakerAllowsVideoCaptureKey @"allowVideo"
#define IKPictureTakerShowRecentPictureKey @"showRecent"
#define IKPictureTakerUpdateRecentPictureKey @"updateRecent"
#define NSTemporaryDirectory() NSFileManager.defaultManager.currentDirectoryPath

@interface NSImage : NSObject
@property(nonatomic, copy) NSData *TIFFRepresentation;
@end
@implementation NSImage
@end
@class IKPictureTaker;
@protocol PictureDelegate
- (void)pictureTakerDidEnd:(IKPictureTaker *)taker returnCode:(NSInteger)code contextInfo:(void *)context;
@end
typedef void (^PictureEnd)(NSInteger);
@interface IKPictureTaker : NSWindow
@property(nonatomic, strong) NSImage *outputImage;
@property(nonatomic) BOOL allowFiles, allowVideo, showRecent, updateRecent;
@end
static IKPictureTaker *taker;
static PictureEnd endPicture;
static unsigned sessions;
static BOOL refuseSheet;
@implementation IKPictureTaker
+ (instancetype)pictureTaker { CHECK(currentQueue == mainQueue); return taker; }
- (void)beginPictureTakerSheetForWindow:(NSWindow *)host withDelegate:(id)delegate
                         didEndSelector:(SEL)action contextInfo:(void *)context {
    CHECK(currentQueue == mainQueue && host && host == NSApp.keyWindow && delegate);
    CHECK([NSStringFromSelector(action) isEqual:@"pictureTakerDidEnd:returnCode:contextInfo:"]);
    CHECK(!host.attachedSheet && !self.sheetParent);
    CHECK(!self.allowFiles && self.allowVideo && !self.showRecent && !self.updateRecent);
    if (throwPresentation) [NSException raise:@"Photo" format:@"Failure presenting sheet"];
    if (refuseSheet) return;
    ++sessions;
    host.attachedSheet = self;
    self.sheetParent = host;
    endPicture = ^(NSInteger code) {
        [delegate pictureTakerDidEnd:self returnCode:code contextInfo:context];
    };
}
@end
static void respondToPicture(NSInteger code) {
    CHECK(taker.sheetParent && taker.sheetParent.attachedSheet == taker && endPicture);
    taker.sheetParent.attachedSheet = nil;
    taker.sheetParent = nil;
    if (endPicture) endPicture(code);
}
