// SDK-only wakeup source. PHP owns all path selection and change detection.
// stdin: NUL-terminated absolute directory names, then an empty name.
// stdout: '+' after all watches are armed, then one byte per event batch.
#define _GNU_SOURCE
#include <dirent.h>
#include <errno.h>
#include <fcntl.h>
#include <poll.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/inotify.h>
#include <sys/prctl.h>
#include <unistd.h>

static int relevant(const struct inotify_event *event, int argc, char **argv) {
    // A directory with an ignored file suffix can still contain source.
    if (!event->len || (event->mask & IN_ISDIR)) return 1;
    size_t size = strlen(event->name);
    for (int i = 1; i < argc; ++i) {
        size_t length = strlen(argv[i]);
        if (size >= length && !memcmp(event->name + size - length, argv[i], length)) return 0;
    }
    return 1;
}

int main(int argc, char **argv) {
    pid_t parent = getppid();
    if (prctl(PR_SET_PDEATHSIG, SIGTERM) != 0 || parent != getppid()) return 1;
    // The preview server may be handling an HTTP connection when it starts us.
    DIR *open = opendir("/proc/self/fd");
    if (!open) return 1;
    struct dirent *item;
    while ((item = readdir(open))) {
        int number = atoi(item->d_name);
        if (number > STDERR_FILENO && number != dirfd(open)) close(number);
    }
    closedir(open);
    int fd = inotify_init1(IN_CLOEXEC);
    if (fd < 0) return 1;
    char *path = NULL;
    size_t capacity = 0;
    for (;;) {
        ssize_t n = getdelim(&path, &capacity, '\0', stdin);
        if (n < 1 || path[n - 1] != '\0') return 1;
        if (n == 1) break;
        if (path[0] != '/' || inotify_add_watch(fd, path, IN_ONLYDIR | IN_DONT_FOLLOW |
            IN_CLOSE_WRITE | IN_DELETE | IN_CREATE | IN_MOVE | IN_MOVE_SELF |
            IN_DELETE_SELF | IN_ATTRIB | IN_MODIFY) < 0) return 1;
    }
    free(path);
    int flags = fcntl(STDOUT_FILENO, F_GETFL);
    if (flags < 0 || fcntl(STDOUT_FILENO, F_SETFL, flags | O_NONBLOCK) < 0) return 1;
    if (write(STDOUT_FILENO, "+", 1) != 1) return 1;
    char buffer[16384] __attribute__((aligned(__alignof__(struct inotify_event))));
    struct pollfd wait[] = {{STDIN_FILENO, POLLIN, 0}, {fd, POLLIN, 0}};
    for (;;) {
        if (poll(wait, 2, -1) < 0) {
            if (errno == EINTR) continue;
            return 1;
        }
        if (wait[0].revents) return 0;
        if (wait[1].revents != POLLIN) return 1;
        ssize_t n = read(fd, buffer, sizeof(buffer));
        if (n <= 0) return 1;
        int changed = 0;
        for (ssize_t at = 0; at < n;) {
            const struct inotify_event *event = (const void *)(buffer + at);
            // Invalidate the entire subscription on overflow or root changes.
            if (event->mask & (IN_Q_OVERFLOW | IN_IGNORED | IN_MOVE_SELF | IN_DELETE_SELF | IN_UNMOUNT)) return 1;
            changed |= relevant(event, argc, argv);
            at += sizeof(*event) + event->len;
        }
        // A full pipe already has a wakeup queued. Continue draining inotify
        // during a long build or while no preview client is connected.
        if (changed && write(STDOUT_FILENO, ".", 1) != 1 && errno != EAGAIN) return 0;
    }
}
