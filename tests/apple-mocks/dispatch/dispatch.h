// Foundation on macOS includes libdispatch before we install the manual clock.
#ifdef __APPLE__
#include_next <dispatch/dispatch.h>
#else
typedef long dispatch_once_t;
static inline void dispatch_once(dispatch_once_t *once, void (^block)(void)) {
    if (!*once) { *once = 1; block(); }
}
#endif
