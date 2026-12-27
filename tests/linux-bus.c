/* Disposable GIO services for the Linux PHP runtime probes. */
#include <gio/gio.h>
#include <stdio.h>
#include <unistd.h>

#define FP "net.reactivated.Fprint"
#define READER "/net/reactivated/Fprint/Device/0"
#define PORTAL "org.freedesktop.portal."
#define DESKTOP "/org/freedesktop/portal/desktop"
#define IN(t) "<arg type='" t "' direction='in'/>"
#define OUT(t) "<arg type='" t "' direction='out'/>"
#define METHOD(n, args) "<method name='" n "'>" args "</method>"
#define VERSION "<property name='version' type='u' access='read'/>"

static const char xml[] =
    "<node><interface name='" FP ".Manager'>"
    METHOD("GetDefaultDevice", OUT("o"))
    "</interface><interface name='" FP ".Device'>"
    METHOD("ListEnrolledFingers", IN("s") OUT("as"))
    METHOD("Claim", IN("s")) METHOD("VerifyStart", IN("s"))
    METHOD("VerifyStop", "") METHOD("Release", "")
    "</interface><interface name='" PORTAL "Screenshot'>" VERSION
    METHOD("Screenshot", IN("s") IN("a{sv}") OUT("o"))
    "</interface><interface name='" PORTAL "Location'>" VERSION
    METHOD("CreateSession", IN("a{sv}") OUT("o"))
    METHOD("Start", IN("o") IN("s") IN("a{sv}") OUT("o"))
    "</interface><interface name='" PORTAL "Session'>"
    METHOD("Close", "") "</interface></node>";

static GDBusNodeInfo *node;
static GDBusConnection *bus;
static guint session_id;
static char *session, *pending;
static gboolean claimed, checking;
static void expose(const char *path, const char *interface);

static void record(const char *event) {
    FILE *file = fopen("events", "a");
    g_assert(file && fprintf(file, "%s\n", event) > 0 && fclose(file) == 0);
}

static void emit(const char *path, const char *interface, const char *name, GVariant *args) {
    g_assert(g_dbus_connection_emit_signal(bus, NULL, path, interface, name, args, NULL));
}

static void reader(const char *method, GVariant *args, GDBusMethodInvocation *call, const char *mode) {
    const char *arg = NULL;
    if (g_variant_n_children(args)) g_variant_get(args, "(&s)", &arg);
    if (g_str_equal(method, "GetDefaultDevice")) {
        record("reader");
        g_dbus_method_invocation_return_value(call, g_variant_new("(o)", READER));
        return;
    }
    if (g_str_equal(method, "ListEnrolledFingers")) {
        g_assert(arg && !*arg);
        record("fingers");
        const char *list[] = {g_str_equal(mode, "empty") ? NULL : "right-index-finger", NULL};
        g_dbus_method_invocation_return_value(call, g_variant_new("(^as)", list));
        return;
    }
    if (g_str_equal(method, "Claim")) {
        g_assert(arg && !*arg && !claimed);
        claimed = TRUE;
        record("claim");
    } else if (g_str_equal(method, "VerifyStart")) {
        g_assert(claimed && !checking && g_str_equal(arg, "any"));
        record("start");
        if (g_str_equal(mode, "failure")) {
            g_dbus_method_invocation_return_dbus_error(call, FP ".Error.Internal", "Synthetic failure");
            return;
        }
        checking = TRUE;
        if (!g_str_equal(mode, "timeout")) {
            g_autofree char *status = g_strconcat("verify-", mode, NULL);
            record("verify-retry-scan");
            emit(READER, FP ".Device", "VerifyStatus", g_variant_new("(sb)", "verify-retry-scan", FALSE));
            record(status);
            emit(READER, FP ".Device", "VerifyStatus", g_variant_new("(sb)", status, TRUE));
        }
    } else if (g_str_equal(method, "VerifyStop")) {
        g_assert(claimed && checking);
        checking = FALSE;
        record("stop");
    } else {
        g_assert(g_str_equal(method, "Release") && claimed && !checking);
        claimed = FALSE;
        record("release");
    }
    g_dbus_method_invocation_return_value(call, NULL);
}

static void location(const char *key, double lat, const char *mode) {
    guint64 us = g_str_equal(mode, "fraction") ? 123456 : g_str_equal(mode, "badtime") ? 1000000 : 0;
    GVariantBuilder data;
    g_variant_builder_init(&data, G_VARIANT_TYPE_VARDICT);
    const char *keys[] = {"Latitude", "Longitude", "Accuracy", "Altitude", "Heading", "Speed"};
    double values[] = {lat, -0.125, 8.5, 21.0, -1.0, -1.0};
    for (guint i = 0; i < G_N_ELEMENTS(keys); i++)
        g_variant_builder_add(&data, "{sv}", keys[i], g_variant_new_double(values[i]));
    g_variant_builder_add(&data, "{sv}", "Description", g_variant_new_string("Synthetic fix"));
    g_variant_builder_add(&data, "{sv}", "Timestamp", g_variant_new("(tt)", (guint64)1700000000, us));
    emit(DESKTOP, PORTAL "Location", "LocationUpdated", g_variant_new("(oa{sv})", key, &data));
}

static void handle(GDBusConnection *conn, const char *sender, const char *path, const char *iface,
                   const char *method, GVariant *args, GDBusMethodInvocation *call, gpointer user) {
    g_autofree char *mode = NULL;
    g_assert(g_file_get_contents("mode", &mode, NULL, NULL));
    if (g_str_has_prefix(iface, FP ".")) {
        reader(method, args, call, mode);
        return;
    }
    if (g_str_equal(method, "Close")) {
        g_assert(session && g_str_equal(session, path));
        g_assert(g_dbus_connection_unregister_object(bus, session_id));
        g_clear_pointer(&session, g_free);
        record("close");
        g_dbus_method_invocation_return_value(call, NULL);
        return;
    }
    gboolean create = g_str_equal(method, "CreateSession");
    gboolean screen = g_str_equal(method, "Screenshot");
    g_autoptr(GVariant) options = g_variant_get_child_value(args, g_variant_n_children(args) - 1);
    const char *token, *window;
    g_assert(g_variant_lookup(options, create ? "session_handle_token" : "handle_token", "&s", &token));
    g_autofree char *id = g_strdelimit(g_strdup(sender + 1), ".", '_');
    g_autofree char *object = g_strdup_printf(DESKTOP "/%s/%s/%s", create ? "session" : "request", id, token);
    if (create) {
        guint32 accuracy;
        g_assert(!session && g_variant_lookup(options, "accuracy", "u", &accuracy) && accuracy == 5);
        session = g_strdup(object);
        expose(session, PORTAL "Session");
        record("create");
    } else {
        g_variant_get_child(args, screen ? 0 : 1, "&s", &window);
        g_assert(!*window);
        if (screen) {
            gboolean interactive, modal;
            g_assert(g_variant_lookup(options, "interactive", "b", &interactive) && interactive);
            g_assert(g_variant_lookup(options, "modal", "b", &modal) && modal);
        } else {
            const char *key;
            g_variant_get_child(args, 0, "&o", &key);
            g_assert(session && g_str_equal(session, key));
        }
        g_autofree char *event = g_strconcat(screen ? "screen:" : "location:", mode, NULL);
        record(event);
        if (g_str_equal(mode, "shutdown") || g_str_equal(mode, "timeout")) {
            g_assert(!pending);
            pending = g_strdup(sender);
            g_assert(g_file_set_contents("pending", "", 0, NULL));
        } else {
            guint32 status = g_str_equal(mode, "cancel") ? 1 : g_str_equal(mode, "error") ? 2 : 0;
            GVariantBuilder data;
            g_variant_builder_init(&data, G_VARIANT_TYPE_VARDICT);
            if (screen && !status) {
                const char *file = g_str_equal(mode, "invalid") ? "bad.png" :
                    g_str_equal(mode, "oversize") ? "large.png" : "Portal Ω.png";
                g_autofree char *full = g_build_filename(g_get_home_dir(), file, NULL);
                g_autofree char *uri = g_filename_to_uri(full, NULL, NULL);
                g_variant_builder_add(&data, "{sv}", "uri", g_variant_new_string(
                    g_str_equal(mode, "remote") ? "https://example.invalid/frame.png" : uri));
            }
            emit(object, PORTAL "Request", "Response", g_variant_new("(ua{sv})", status, &data));
            if (!screen && !status) {
                location(DESKTOP "/unrelated", 12, mode);
                location(session, g_str_equal(mode, "invalid") ? -99 : 51.5, mode);
            }
        }
    }
    g_dbus_method_invocation_return_value(call, g_variant_new("(o)", object));
}

static GVariant *version(GDBusConnection *conn, const char *sender, const char *path, const char *iface,
                         const char *property, GError **error, gpointer user) {
    g_assert(g_str_equal(property, "version"));
    return g_variant_new_uint32(2);
}

static void expose(const char *path, const char *interface) {
    static const GDBusInterfaceVTable table = {.method_call = handle, .get_property = version};
    guint registration = g_dbus_connection_register_object(bus, path,
        g_dbus_node_info_lookup_interface(node, interface), &table, NULL, NULL, NULL);
    g_assert(registration);
    if (g_str_equal(interface, PORTAL "Session")) session_id = registration;
}

static void changed(GDBusConnection *conn, const char *sender, const char *path, const char *iface,
                    const char *signal, GVariant *args, gpointer user) {
    const char *name, *old, *now;
    g_variant_get(args, "(&s&s&s)", &name, &old, &now);
    if (pending && !*now && g_str_equal(name, pending)) {
        g_clear_pointer(&pending, g_free);
        record("disconnect");
    }
}

int main(int argc, char **argv) {
    g_autofree char *cwd = g_get_current_dir();
    if (argc != 2 || !g_getenv("DBUS_SESSION_BUS_ADDRESS") || !g_str_equal(cwd, g_get_home_dir())
        || !g_file_test(".bus-fixture", G_FILE_TEST_IS_REGULAR)) return 2;
    alarm(340);
    node = g_dbus_node_info_new_for_xml(xml, NULL);
    bus = g_bus_get_sync(G_BUS_TYPE_SESSION, NULL, NULL);
    g_assert(node && bus);
    gboolean bio = g_str_equal(argv[1], "biometrics");
    if (bio) {
        expose("/net/reactivated/Fprint/Manager", FP ".Manager");
        expose(READER, FP ".Device");
    } else {
        expose(DESKTOP, PORTAL "Location");
        expose(DESKTOP, PORTAL "Screenshot");
        g_dbus_connection_signal_subscribe(bus, "org.freedesktop.DBus", "org.freedesktop.DBus",
            "NameOwnerChanged", NULL, NULL, G_DBUS_SIGNAL_FLAGS_NONE, changed, NULL, NULL);
    }
    g_autoptr(GVariant) result = g_dbus_connection_call_sync(bus, "org.freedesktop.DBus",
        "/org/freedesktop/DBus", "org.freedesktop.DBus", "RequestName",
        g_variant_new("(su)", bio ? FP : PORTAL "Desktop", 4u), G_VARIANT_TYPE("(u)"),
        G_DBUS_CALL_FLAGS_NONE, 5000, NULL, NULL);
    guint32 owner;
    g_assert(result);
    g_variant_get(result, "(u)", &owner);
    g_assert(owner == 1 && g_file_set_contents("ready", "", 0, NULL));
    g_main_loop_run(g_main_loop_new(NULL, FALSE));
    return 0;
}
