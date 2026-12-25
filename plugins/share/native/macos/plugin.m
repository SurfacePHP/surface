#import <AppKit/AppKit.h>
#define PLUGIN_ID "share"
#include "abi.h"
#include "requests.h"

static NSSharingServicePicker *activePicker;
static NSString *choiceToken;

static void closePicker(NSSharingServicePicker *picker, NSString *title, NSString *error) {
    if (!picker || activePicker != picker) return;
    NSString *token = choiceToken;
    activePicker = nil;
    choiceToken = nil;
    picker.delegate = nil;
    if (token) finish_request(token, error ? failure(error) : success(title.length ? title : nil));
}

__attribute__((visibility("default"))) void surface_plugin_shutdown(void) {
    void (^stop)(void) = ^{ closePicker(activePicker, nil, @"Sharing host closed."); };
    if (NSThread.isMainThread) stop();
    else dispatch_async(dispatch_get_main_queue(), stop);
}

@interface SurfaceShareDelegate : NSObject <NSSharingServicePickerDelegate>
@end

@implementation SurfaceShareDelegate
- (void)sharingServicePicker:(NSSharingServicePicker *)picker
       didChooseSharingService:(NSSharingService *)service {
    closePicker(picker, service.title, nil);
}
@end

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload) {
    return submit(operation, payload, ^(NSString *token) {
        BOOL choose = [operation isEqual:@"chooseText"] || [operation isEqual:@"chooseFiles"];
        NSMutableArray *items = [NSMutableArray array];
        if ([operation isEqual:@"files"] || [operation isEqual:@"chooseFiles"]) {
            NSArray *paths = payload[@"paths"];
            if (![paths isKindOfClass:NSArray.class] || !paths.count || paths.count > 32) {
                finish_request(token, failure(@"Expected 1 to 32 file paths.")); return;
            }
            for (NSString *path in paths) {
                if (![path isKindOfClass:NSString.class] || !path.isAbsolutePath ||
                    [path rangeOfString:@"\0"].location != NSNotFound) {
                    finish_request(token, failure(@"Invalid attachment path.")); return;
                }
                NSString *resolved = path.stringByResolvingSymlinksInPath;
                NSFileManager *files = NSFileManager.defaultManager;
                if (![[files attributesOfItemAtPath:resolved error:NULL][NSFileType] isEqual:NSFileTypeRegular] ||
                    ![files isReadableFileAtPath:resolved]) {
                    finish_request(token, failure(@"Expected a readable file.")); return;
                }
                [items addObject:[NSURL fileURLWithPath:resolved]];
            }
        } else if ([operation isEqual:@"text"] || [operation isEqual:@"chooseText"]) {
            NSString *value = text(payload, @"text");
            if (!value || (choose && ([value rangeOfString:@"\0"].location != NSNotFound ||
                                    ![value stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length
                                    || [value lengthOfBytesUsingEncoding:NSUTF8StringEncoding] > 16384))) {
                finish_request(token, failure(@"Invalid share text.")); return;
            }
            [items addObject:value];
        } else { finish_request(token, failure(@"Unknown share operation.")); return; }
        NSView *view = NSApp.keyWindow.contentView;
        if (!view) { finish_request(token, failure(@"Sharing requires an active window.")); return; }
        if (activePicker) { finish_request(token, failure(@"A sharing picker is already open.")); return; }
        NSSharingServicePicker *picker = [[NSSharingServicePicker alloc] initWithItems:items];
        if (!picker) { finish_request(token, failure(@"Sharing picker unavailable.")); return; }
        static SurfaceShareDelegate *delegate;
        if (!delegate) delegate = [[SurfaceShareDelegate alloc] init];
        picker.delegate = delegate;
        activePicker = picker;
        @try {
            if (!view.window || view.window != NSApp.keyWindow) {
                closePicker(picker, nil, nil);
                finish_request(token, failure(@"Sharing window is no longer active."));
                return;
            }
            choiceToken = choose ? token : nil;
            __weak NSSharingServicePicker *owner = picker;
            dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 240 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
                closePicker(owner, nil, @"Sharing picker timed out.");
            });
            [picker showRelativeToRect:view.bounds ofView:view preferredEdge:NSMinYEdge];
            if (!choose) finish_request(token, success(@YES));
        } @catch (NSException *exception) {
            closePicker(picker, nil, @"Cannot present sharing picker.");
            finish_request(token, failure(@"Cannot present sharing picker."));
        }
    });
}
