// A default route can exist behind a captive portal without internet access.
#import <netinet/in.h>
#ifdef GNUSTEP
#define sin_len sin_zero[0]
#endif
typedef const void *SCNetworkReachabilityRef;
typedef unsigned SCNetworkReachabilityFlags;
enum { kSCNetworkReachabilityFlagsReachable = 1, kSCNetworkReachabilityFlagsConnectionRequired = 2 };
static SCNetworkReachabilityRef SCNetworkReachabilityCreateWithAddress(const void *alloc, const struct sockaddr *addr) {
    return addr;
}
static BOOL SCNetworkReachabilityGetFlags(SCNetworkReachabilityRef ref, SCNetworkReachabilityFlags *flags) {
    *flags = kSCNetworkReachabilityFlagsReachable;
    return YES;
}
#define CFRelease(p) ((void)(p))
