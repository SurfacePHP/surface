#import "SurfaceApplePlugin.h"
#include <string.h>

static BOOL printing;

SURFACE_APPLE_PLUGIN(printing, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    if ([op isEqual:@"available"]) { done(@([UIPrintInteractionController isPrintingAvailable]), nil); return; }
    if (![op isEqual:@"pdf"]) { done(nil, @"invalid"); return; }
    if (printing) { done(nil, @"busy"); return; }
    UIViewController *host = surface_apple_presenter();
    if (!host || ![UIPrintInteractionController isPrintingAvailable]) { done(nil, @"unavailable"); return; }
    NSString *title = args[@"title"], *encoded = args[@"pdf"];
    if (![title isKindOfClass:NSString.class] || !title.length || title.length > 128 ||
        ![encoded isKindOfClass:NSString.class] || encoded.length > 11184812) { done(nil, @"invalid"); return; }
    NSData *data = [[NSData alloc] initWithBase64EncodedString:encoded options:0];
    if (data.length < 8 || data.length > 8388608 || memcmp(data.bytes, "%PDF-", 5) ||
        ![UIPrintInteractionController canPrintData:data]) { done(nil, @"invalid"); return; }
    UIPrintInteractionController *controller = UIPrintInteractionController.sharedPrintController;
    UIPrintInfo *info = [UIPrintInfo printInfo];
    info.jobName = title;
    info.outputType = UIPrintInfoOutputGeneral;
    controller.printInfo = info;
    controller.printingItem = data;
    printing = YES;
    UIPrintInteractionCompletionHandler finish = ^(UIPrintInteractionController *dialog, BOOL completed, NSError *error) {
        dialog.printingItem = nil;
        printing = NO;
        if (error) done(nil, @"failed");
        else done(completed ? @"submitted" : @"cancelled", nil);
    };
    BOOL shown = UIDevice.currentDevice.userInterfaceIdiom == UIUserInterfaceIdiomPad
        ? [controller presentFromRect:host.view.bounds inView:host.view animated:YES completionHandler:finish]
        : [controller presentAnimated:YES completionHandler:finish];
    if (!shown) { controller.printingItem = nil; printing = NO; done(nil, @"unavailable"); }
})
