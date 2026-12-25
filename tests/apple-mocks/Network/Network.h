typedef struct {
    BOOL connected;
    BOOL expensive;
    unsigned interfaces;
} *nw_path_t;
enum { nw_interface_type_wifi = 1, nw_interface_type_cellular = 2, nw_interface_type_wired = 4,
       nw_path_status_satisfied = 1 };
typedef void (^PathUpdate)(nw_path_t);
@interface PathMonitor : NSObject
@property(nonatomic, copy) PathUpdate update;
@property(nonatomic, strong) dispatch_queue_t queue;
@property(nonatomic) BOOL started;
@property(nonatomic) NSUInteger cancellations;
@end
@implementation PathMonitor
@end
typedef PathMonitor *nw_path_monitor_t;
static PathMonitor *latest;
static BOOL failMonitor;

static nw_path_monitor_t nw_path_monitor_create(void) { return latest = failMonitor ? nil : [PathMonitor new]; }
static void nw_path_monitor_set_queue(PathMonitor *monitor, NSObject *queue) {
    CHECK(!monitor.started && queue != mainQueue);
    monitor.queue = queue;
}
static void nw_path_monitor_set_update_handler(PathMonitor *monitor, PathUpdate update) {
    CHECK(!monitor.started);
    monitor.update = update;
}
static void nw_path_monitor_start(PathMonitor *monitor) {
    CHECK(monitor.queue && monitor.update && !monitor.started);
    monitor.started = YES;
}
static void nw_path_monitor_cancel(PathMonitor *monitor) {
    CHECK(monitor.started && currentQueue == monitor.queue);
    ++monitor.cancellations;
    CHECK(monitor.cancellations == 1);
}
static int nw_path_get_status(nw_path_t path) { return path->connected; }
static BOOL nw_path_is_expensive(nw_path_t path) { return path->expensive; }
static BOOL nw_path_uses_interface_type(nw_path_t path, unsigned type) { return (path->interfaces & type) != 0; }
