#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#define SURFACE_PRESENTATION SurfaceShareSheet
#include "presentation.h"

@interface SurfaceShareRequest : SurfaceShareSheet
@end
@implementation SurfaceShareRequest
- (void)detach:(UIViewController *)controller {
    ((UIActivityViewController *)controller).completionWithItemsHandler = nil;
}
@end
#endif

SURFACE_APPLE_PLUGIN(share, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    BOOL choose = [op isEqualToString:@"chooseText"] || [op isEqualToString:@"chooseFiles"];
    NSMutableArray *items = [NSMutableArray array];
    if ([op isEqualToString:@"files"] || [op isEqualToString:@"chooseFiles"]) {
        NSArray *paths = args[@"paths"];
        if (![paths isKindOfClass:NSArray.class] || !paths.count || paths.count > 32) {
            done(nil, @"Expected 1 to 32 file paths"); return;
        }
        NSString *root = [NSHomeDirectory().stringByResolvingSymlinksInPath stringByAppendingString:@"/"];
        for (NSString *path in paths) {
            if (![path isKindOfClass:NSString.class] || !path.isAbsolutePath ||
                [path rangeOfString:@"\0"].location != NSNotFound) {
                done(nil, @"Invalid attachment path"); return;
            }
            NSString *resolved = path.stringByResolvingSymlinksInPath;
            NSURL *url = [NSURL fileURLWithPath:resolved];
            NSFileManager *files = NSFileManager.defaultManager;
            if (![resolved hasPrefix:root] ||
                ![[files attributesOfItemAtPath:resolved error:NULL][NSFileType] isEqual:NSFileTypeRegular] ||
                ![files isReadableFileAtPath:resolved]) {
                done(nil, @"Expected a readable app-private file"); return;
            }
            [items addObject:url];
        }
    } else if ([op isEqualToString:@"text"] || [op isEqualToString:@"chooseText"]) {
        NSString *value = args[@"text"];
        if (![value isKindOfClass:NSString.class] ||
            (choose && ([value rangeOfString:@"\0"].location != NSNotFound ||
                        ![value stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length
                       || [value lengthOfBytesUsingEncoding:NSUTF8StringEncoding] > 16384))) {
            done(nil, @"Invalid share text"); return;
        }
        [items addObject:value];
    } else {
        done(nil, @"Invalid share operation");
        return;
    }
    SurfaceShareRequest *request = [SurfaceShareRequest begin:done];
    if (!request) return;
    if (!choose) request.cancelled = @NO;
    @try {
        UIView *view = request.host.view;
        if (!view) { [request finish:nil error:@"Sharing view unavailable"]; return; }
        UIActivityViewController *activity = [[UIActivityViewController alloc] initWithActivityItems:items
                                                                               applicationActivities:nil];
        activity.popoverPresentationController.sourceView = view;
        activity.popoverPresentationController.sourceRect =
            CGRectMake(CGRectGetMidX(view.bounds), CGRectGetMidY(view.bounds), 1, 1);
        __weak SurfaceShareRequest *owner = request;
        activity.completionWithItemsHandler = ^(UIActivityType type, BOOL completed, NSArray *returned, NSError *error) {
            dispatch_async(dispatch_get_main_queue(), ^{
                if (!owner.current) return;
                if (error) [owner finish:nil error:@"Sharing failed"];
                else if (!choose) [owner finish:@YES error:nil];
                else [owner finish:completed && [type isKindOfClass:NSString.class] && type.length ? type : nil error:nil];
            });
        };
        [request present:activity handoff:!choose];
    } @catch (NSException *exception) {
        [request finish:nil error:@"Sharing unavailable"];
    }
#else
    done(nil, @"Text sharing is unavailable on tvOS");
#endif
})
