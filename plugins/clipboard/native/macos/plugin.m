#import <AppKit/AppKit.h>
#define PLUGIN_ID "clipboard"
#include "abi.h"
#include "requests.h"

static NSDictionary *clipboard(NSString *operation, NSDictionary *payload) {
    NSPasteboard *board = NSPasteboard.generalPasteboard;
    if (!board) return failure(@"Clipboard unavailable.");
    if ([operation isEqualToString:@"readText"]) {
        return success([board stringForType:NSPasteboardTypeString]);
    }
    if ([operation isEqualToString:@"writeText"]) {
        NSString *value = text(payload, @"text");
        if (!value) return failure(@"Invalid clipboard text.");
        [board clearContents];
        return [board setString:value forType:NSPasteboardTypeString]
            ? success(@YES) : failure(@"Cannot write clipboard text.");
    }
    return failure(@"Unknown clipboard operation.");
}

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload) {
    return submit(operation, payload, ^(NSString *token) {
        finish_request(token, clipboard(operation, payload));
    });
}
