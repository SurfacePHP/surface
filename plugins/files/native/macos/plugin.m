#import <AppKit/AppKit.h>
#define PLUGIN_ID "files"
#include "abi.h"
#include "requests.h"
#include "../apple-stream.h"

static NSOpenPanel *activePanel;
static NSString *panelToken;

static void abortPanel(NSString *token, NSString *reason) {
    if (!token || ![panelToken isEqual:token]) return;
    NSOpenPanel *panel = activePanel;
    activePanel = nil;
    panelToken = nil;
    [panel cancel:nil];
    finish_request(token, failure(reason));
}

__attribute__((visibility("default"))) void surface_plugin_shutdown(void) {
    void (^closeAll)(void) = ^{
        abortPanel(panelToken, @"Document host closed.");
        shutdownDocuments();
    };
    if (NSThread.isMainThread) closeAll();
    else dispatch_async(dispatch_get_main_queue(), closeAll);
}

static void startFileRequest(NSString *operation, NSDictionary *payload, NSString *token) {
    DocumentReply reply = ^(id value, NSString *error) {
        finish_request(token, error ? failure(error) : success(value));
    };
    if (activePanel || activeIO) { reply(nil, @"Document picker or stream is busy."); return; }
    if ([operation isEqual:@"read"] || [operation isEqual:@"close"]) {
        streamOperation(operation, payload, reply);
        return;
    }
    BOOL streaming = [operation isEqual:@"open"], multiple = [operation isEqual:@"pickMany"];
    if (!multiple && !streaming && ![operation isEqual:@"pick"]) {
        reply(nil, @"Unknown files operation."); return;
    }
    NSNumber *limit = multiple ? payload[@"limit"] : @1;
    if (!validDocumentLimit(limit)) { reply(nil, @"Invalid document limit."); return; }
    UTType *type = documentType(payload[@"mimeType"]);
    if (!type) { reply(nil, @"Invalid or unsupported MIME type."); return; }
    NSOpenPanel *panel = NSOpenPanel.openPanel;
    if (!panel) { reply(nil, @"File picker unavailable."); return; }
    panel.canChooseFiles = YES;
    panel.canChooseDirectories = NO;
    panel.allowsMultipleSelection = multiple;
    if (![payload[@"mimeType"] isEqual:@"*/*"]) panel.allowedContentTypes = @[type];
    activePanel = panel;
    panelToken = token;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 240 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        abortPanel(token, @"Document picker timed out.");
    });
    @try {
        [panel beginWithCompletionHandler:^(NSModalResponse response) {
            if (![panelToken isEqual:token]) return;
            NSArray<NSURL *> *urls = [activePanel.URLs copy];
            panelToken = nil;
            activePanel = nil;
            if (response != NSModalResponseOK) { reply(nil, nil); return; }
            selectedDocuments(urls, streaming, multiple, limit.unsignedIntegerValue, reply);
        }];
    } @catch (NSException *exception) {
        abortPanel(token, @"Cannot open file picker.");
    }
}

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload) {
    return submit(operation, payload, ^(NSString *token) {
        startFileRequest(operation, payload, token);
    });
}
