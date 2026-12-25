// Unlike other iOS plugins, Device is synchronous and owns its C envelope.
static void deviceResult(const char *name, const char *payload, BOOL valid) {
    ++calls;
    char *raw = surface_plugin_device_call(name, payload);
    CHECK(raw);
    if (!raw) return;
    ++replies;
    NSData *data = [NSData dataWithBytes:raw length:strlen(raw)];
    surface_plugin_device_free(raw);
    NSDictionary *reply = [NSJSONSerialization JSONObjectWithData:data options:0 error:NULL];
    CHECK([reply isKindOfClass:NSDictionary.class] && [reply[@"ok"] isEqual:@(valid)]);
    if (valid) {
        #if defined(__aarch64__) || defined(__arm64__)
        NSString *arch = @"aarch64";
        #else
        NSString *arch = @"x86_64";
        #endif
        CHECK([reply[@"value"] isEqual:@{@"family":@"unix", @"platform":@"ios", @"architecture":arch}]);
        CHECK(!reply[@"error"]);
    } else {
        CHECK([reply[@"error"] isKindOfClass:NSString.class] && [reply[@"error"] length] && !reply[@"value"]);
    }
    CHECK(!tasks.count);
}
static void test(void) {
    CHECK(surface_plugin_device_abi_version() == 1 && !strcmp("device", surface_plugin_device_id()));
    deviceResult("info", "[]", YES);
    deviceResult("info", "{}", YES);
    deviceResult("poll", "{}", NO);
    deviceResult(NULL, "[]", NO);
    deviceResult("info", NULL, NO);
    deviceResult("\xff", "[]", NO);
    deviceResult("info", "\xff", NO);
    deviceResult("info", "{", NO);
    deviceResult("info", "[]", YES);
    surface_plugin_device_free(NULL);
}
