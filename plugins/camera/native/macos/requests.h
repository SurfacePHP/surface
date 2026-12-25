// Distributed in each plugin's native/macos directory. Never wait for
// AppKit on the PHP worker: the UI may itself be waiting for PHP.
static NSMutableDictionary<NSString *, id> *requests;
static NSMutableDictionary<NSString *, NSNumber *> *requestDeadlines;

// Caller holds the requests monitor. A worker can exit without polling.
static BOOL valid_request(NSString *token, NSTimeInterval now) {
    if (!token.length || !requests[token]) return NO;
    if (requestDeadlines[token].doubleValue > now) return YES;
    [requests removeObjectForKey:token];
    [requestDeadlines removeObjectForKey:token];
    return NO;
}

static void finish_request(NSString *token, NSDictionary *result) {
    @synchronized (requests) {
        if (!valid_request(token, NSProcessInfo.processInfo.systemUptime) || requests[token] != NSNull.null) return;
        requests[token] = [result[@"ok"] boolValue]
            ? success(@{@"done": @YES, @"value": result[@"value"]}) : result;
    }
}

static NSDictionary *poll_request(NSDictionary *payload) {
    NSString *token = text(payload, @"request");
    @synchronized (requests) {
        if (!valid_request(token, NSProcessInfo.processInfo.systemUptime)) return failure(@"Unknown native request.");
        id result = requests[token];
        if (result == NSNull.null) return success(@{@"done": @NO});
        [requests removeObjectForKey:token];
        [requestDeadlines removeObjectForKey:token];
        return result;
    }
}

static NSDictionary *submit(NSString *op, NSDictionary *args, void (^start)(NSString *)) {
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        requests = [NSMutableDictionary dictionary];
        requestDeadlines = [NSMutableDictionary dictionary];
    });
    if ([op isEqual:@"poll"]) return poll_request(args);
    NSString *token = NSUUID.UUID.UUIDString;
    @synchronized (requests) {
        NSTimeInterval now = NSProcessInfo.processInfo.systemUptime;
        for (NSString *key in requestDeadlines.allKeys) valid_request(key, now);
        if (requests.count >= 128) return failure(@"busy");
        requests[token] = NSNull.null;
        requestDeadlines[token] = @(now + 600);
    }
    dispatch_async(dispatch_get_main_queue(), ^{
        @synchronized (requests) {
            if (!valid_request(token, NSProcessInfo.processInfo.systemUptime)) return;
        }
        @try { start(token); }
        @catch (NSException *exception) { finish_request(token, failure(@"Native operation failed")); }
    });
    return success(@{@"request":token});
}
