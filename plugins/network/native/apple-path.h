#import <Network/Network.h>
#import <dispatch/dispatch.h>

typedef void (^SurfacePathReply)(id, NSString *);

// The main queue owns the set of active requests. Only the monitor queue
// may consume an update, a timeout or a shutdown after start.
@interface SurfacePathRequest : NSObject
@property(nonatomic, strong) nw_path_monitor_t monitor;
@property(nonatomic, copy) SurfacePathReply reply;
@end

static NSMutableSet<SurfacePathRequest *> *networkRequests;
static dispatch_queue_t networkQueue;

@implementation SurfacePathRequest
- (void)finish:(id)value error:(NSString *)error {
    if (!self.monitor) return;
    nw_path_monitor_t monitor = self.monitor;
    self.monitor = nil;
    nw_path_monitor_cancel(monitor);
    dispatch_async(dispatch_get_main_queue(), ^{
        [networkRequests removeObject:self];
        self.reply(value, error);
        self.reply = nil;
    });
}

+ (void)terminate:(NSNotification *)note {
    if (!networkRequests.count) return;
    NSArray *pending = networkRequests.allObjects;
    dispatch_async(networkQueue, ^{
        for (SurfacePathRequest *job in pending) [job finish:nil error:@"Network host closed"];
    });
}

+ (void)status:(SurfacePathReply)reply {
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        networkQueue = dispatch_queue_create("dev.surfacephp.network", DISPATCH_QUEUE_SERIAL);
        networkRequests = [NSMutableSet new];
#if TARGET_OS_IOS
        [NSNotificationCenter.defaultCenter addObserver:SurfacePathRequest.class selector:@selector(terminate:)
            name:UIApplicationWillTerminateNotification object:nil];
#endif
    });
    nw_path_monitor_t monitor = nw_path_monitor_create();
    if (!monitor) { reply(nil, @"Cannot monitor network status"); return; }
    SurfacePathRequest *job = [SurfacePathRequest new];
    job.monitor = monitor;
    job.reply = reply;
    [networkRequests addObject:job];
    __weak SurfacePathRequest *owner = job;
    nw_path_monitor_set_queue(monitor, networkQueue);
    nw_path_monitor_set_update_handler(monitor, ^(nw_path_t path) {
        SurfacePathRequest *request = owner;
        if (!request.monitor) return;
        BOOL connected = nw_path_get_status(path) == nw_path_status_satisfied;
        NSMutableArray *transports = [NSMutableArray new];
        if (nw_path_uses_interface_type(path, nw_interface_type_wifi)) [transports addObject:@"wifi"];
        if (nw_path_uses_interface_type(path, nw_interface_type_cellular)) [transports addObject:@"cellular"];
        if (nw_path_uses_interface_type(path, nw_interface_type_wired)) [transports addObject:@"ethernet"];
        [request finish:@{@"connected": @(connected), @"internet": NSNull.null, @"validated": NSNull.null,
            @"metered": NSNull.null, @"transports": transports, @"expensive": @(nw_path_is_expensive(path))} error:nil];
    });
    nw_path_monitor_start(monitor);
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 5 * NSEC_PER_SEC), networkQueue, ^{
        [owner finish:nil error:@"Network status timed out"];
    });
}
@end
