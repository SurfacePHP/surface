#include <mach-o/dyld.h>
#include <limits.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

static void join(char *out, const char *base, const char *suffix) {
    if (snprintf(out, PATH_MAX, "%s/%s", base, suffix) >= PATH_MAX) {
        fputs("SurfacePHP: path too long\n", stderr);
        exit(1);
    }
}

int main(int argc, char **argv) {
    char executable[PATH_MAX], macos[PATH_MAX], resources[PATH_MAX];
    char project[PATH_MAX], entry[PATH_MAX], path[PATH_MAX];
    uint32_t length = sizeof(executable);
    int check = argc > 1 && strcmp(argv[1], "--check") == 0;
    int first = 1 + check;
    if (argc > first + 1) {
        fputs("Usage: surface [--check] [project]\n", stderr);
        return 2;
    }
    if (_NSGetExecutablePath(executable, &length) != 0 ||
        !realpath(executable, macos)) {
        fputs("SurfacePHP: cannot locate application bundle\n", stderr);
        return 1;
    }
    *strrchr(macos, '/') = '\0';
    join(resources, macos, "../Resources");
    join(path, resources, "app-id");
    FILE *file = fopen(path, "r");
    if (file) {
        char id[256];
        if (!fgets(id, sizeof(id), file) || setenv("SURFACE_APP_ID", id, 1)) return 1;
        fclose(file);
    }
    unsetenv("SURFACE_LAUNCH_SHORTCUT");
    if (!check && argc == 2 && !strncmp(argv[1], "--surface-shortcut=", 19)) {
        if (setenv("SURFACE_LAUNCH_SHORTCUT", argv[1]+19, 1)) return 1;
        first++;
    }
    join(path, resources, "sdk/autoload.php");
    if (setenv("SURFACE_AUTOLOAD", path, 1) != 0) return 1;
    if (argc > first) {
        // The CLI stages libraries and settings together for run/check.
        if (unsetenv("SURFACE_MACOS_PLUGIN_LIBRARIES") != 0) return 1;
        if (!realpath(argv[first], project)) {
            perror("SurfacePHP project");
            return 1;
        }
    } else {
        join(project, resources, "app");
        join(path, macos, "../Frameworks/plugins");
        if (setenv("SURFACE_MACOS_PLUGIN_LIBRARIES", path, 1) != 0) return 1;
        // Existing plugins resolve their settings using SURFACE_PLUGIN_DIR.
        join(path, resources, "plugins");
        if (setenv("SURFACE_PLUGIN_DIR", path, 1) != 0) return 1;
    }
    join(path, project, "surface.web.json");
    if (access(path, F_OK) == 0) {
        fputs("SurfacePHP: macOS web mode is not implemented\n", stderr);
        return 1;
    }
    if (chdir(project) != 0) {
        perror("SurfacePHP project");
        return 1;
    }
    join(entry, project, "app.php");
    join(path, macos, "surface.bin");
    char *args[] = {path, check ? "--check" : entry, check ? entry : NULL, NULL};
    execv(path, args);
    perror("SurfacePHP runtime");
    return 1;
}
