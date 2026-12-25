static NSString *const address = @"FBEFC7BB-519D-41DE-9999-221090F20F2A";
static CBCharacteristic *field;
static CBService *service;
static void state(CBManagerState value) {
    manager.state = value;
    [manager.delegate centralManagerDidUpdateState:manager];
}
static Reply *start(BOOL wait) {
    return call(@"connect", @{@"address":address, @"wait":@(wait)});
}
static void connected(void) {
    peripheral.state = CBPeripheralStateConnected;
    [manager.delegate centralManager:manager didConnectPeripheral:peripheral];
}
static void connectNow(void) {
    Reply *r = start(YES);
    CHECK(!r.count);
    expect(call(@"state", @{}), @"connecting");
    connected();
    connected();
    expect(r, @YES);
    expect(call(@"state", @{}), @"connected");
}
static Reply *io(id data) {
    NSMutableDictionary *args = [@{@"service":@"00001800-0000-1000-8000-00805f9b34fb",
        @"characteristic":@"00002a00-0000-1000-8000-00805f9b34fb"} mutableCopy];
    if (data) args[@"bytes"] = data;
    return call(data ? @"write" : @"read", args);
}
static id<CBPeripheralDelegate> discover(void) {
    id<CBPeripheralDelegate> target = peripheral.delegate;
    CHECK(target);
    [target peripheral:peripheral didDiscoverServices:nil];
    [target peripheral:peripheral didDiscoverServices:problem(2)];
    [target peripheral:peripheral didDiscoverCharacteristicsForService:[CBService new] error:nil];
    [target peripheral:peripheral didDiscoverCharacteristicsForService:service error:nil];
    [target peripheral:peripheral didDiscoverCharacteristicsForService:service error:nil];
    return target;
}
static void test(void) {
    purposes = @{@"NSBluetoothAlwaysUsageDescription":@"Connect to the test peripheral"};
    peripheral = [CBPeripheral new];
    peripheral.identifier = [[NSUUID alloc] initWithUUIDString:address];
    service = [CBService new];
    service.UUID = [CBUUID UUIDWithString:@"1800"];
    field = [CBCharacteristic new];
    field.UUID = [CBUUID UUIDWithString:@"2A00"];
    field.properties = CBCharacteristicPropertyRead | CBCharacteristicPropertyWrite;
    service.characteristics = @[field];
    peripheral.services = @[service];
    expect(call(@"available", @{}), @YES);
    CHECK(!manager);
    Reply *r = call(@"authorize", @{});
    CHECK(manager && manager.delegate && !r.count);
    bluetoothPermission = CBManagerAuthorizationAllowedAlways;
    state(CBManagerStatePoweredOn);
    expect(r, @YES);
    connectNow();
    NSArray *bytes = @[@0, @127, @128, @255];
    r = io(bytes);
    id<CBPeripheralDelegate> writer = peripheral.delegate;
    [writer peripheral:peripheral didDiscoverServices:nil];
    [writer peripheral:peripheral didDiscoverServices:nil];
    [writer peripheral:peripheral didDiscoverCharacteristicsForService:service error:nil];
    [writer peripheral:peripheral didDiscoverCharacteristicsForService:service error:nil];
    CHECK(peripheral.servicesCalls == 1 && peripheral.fieldCalls == 1 && peripheral.writes == 1 && !r.count);
    CHECK([peripheral.sent isEqual:[NSData dataWithBytes:"\0\x7f\x80\xff" length:4]]);
    [writer peripheral:peripheral didWriteValueForCharacteristic:field error:nil];
    [writer peripheral:peripheral didWriteValueForCharacteristic:field error:problem(1)];
    expect(r, @YES);
    expect(call(@"disconnect", @{}), @YES);
    drain();
    expect(start(NO), @YES);
    expect(call(@"state", @{}), @"connecting");
    drain();
    expect(call(@"state", @{}), @"disconnected");
    if (failures) return;

    expect(call(@"disconnect", @{}), @YES);
    reject(call(@"connectedName", @{}), @"connected");
    for (id n in @[@0, @31, @YES, @1.5, @"3", NSNull.null]) reject(call(@"scan", @{@"seconds":n}), @"Invalid");
    for (id wait in @[@0, @1, NSNull.null]) reject(call(@"connect", @{@"address":address, @"wait":wait}), @"Invalid");
    reject(call(@"connect", @{@"address":@"invalid", @"wait":@YES}), @"Invalid");
    reject(call(@"connect", @{@"address":NSUUID.UUID.UUIDString, @"wait":@YES}), @"Scan");
    expect(call(@"requestEnable", @{}), @YES);
    r = call(@"scan", @{@"seconds":@3});
    CHECK(manager.isScanning && !r.count);
    reject(start(YES), @"pending");
    [manager.delegate centralManager:manager didDiscoverPeripheral:peripheral advertisementData:@{} RSSI:@-70];
    [manager.delegate centralManager:manager didDiscoverPeripheral:peripheral
        advertisementData:@{@"name":@"Радио", @"connectable":@YES} RSSI:@-45];
    fire(3);
    expect(r, @[@{@"name":@"Радио", @"connectable":@YES, @"rssi":@-45, @"address":address}]);
    CHECK(!manager.isScanning && manager.scans == manager.stops);
    [manager.delegate centralManager:manager didDiscoverPeripheral:peripheral advertisementData:@{} RSSI:@-50];
    r = call(@"scan", @{@"seconds":@1});
    drain();
    expect(r, @[]);
    r = call(@"scan", @{@"seconds":@30});
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    reject(r, @"disconnected");
    CHECK(!manager.isScanning && manager.scans == manager.stops);
    drain();
    throwScan = YES;
    reject(call(@"scan", @{@"seconds":@2}), @"unavailable");
    throwScan = NO;
    throwConnect = YES;
    reject(start(YES), @"unavailable");
    throwConnect = NO;
    drain();
    r = start(YES);
    fire(15);
    reject(r, @"timed out");
    CHECK(peripheral.state == CBPeripheralStateDisconnected && !peripheral.delegate);
    r = start(YES);
    [manager.delegate centralManager:manager didConnectPeripheral:peripheral];
    CHECK(!r.count);
    peripheral.state = CBPeripheralStateDisconnected;
    [manager.delegate centralManager:manager didFailToConnectPeripheral:peripheral error:problem(2)];
    reject(r, @"disconnected");
    drain();
    connectNow();
    expect(call(@"connectedName", @{}), nil);
    peripheral.name = @"Peripheral Ω";
    expect(call(@"connectedName", @{}), peripheral.name);
    for (id bad in @[@[@-1], @[@256], @[@YES], @[@0.5], @[@"1"], @[@1, NSNull.null], @NO])
        reject(io(bad), @"Invalid");
    reject(call(@"read", @{@"service":@1, @"characteristic":@"2A00"}), @"UUID");
    reject(call(@"read", @{@"service":@"1800", @"characteristic":@"bad"}), @"UUID");
    r = io(nil);
    reject(io(bytes), @"pending");
    id<CBPeripheralDelegate> previous = discover();
    CHECK(!r.count && peripheral.reads == 1);
    [previous peripheral:peripheral didUpdateValueForCharacteristic:[CBCharacteristic new] error:nil];
    CHECK(!r.count);
    field.value = peripheral.sent;
    [previous peripheral:peripheral didUpdateValueForCharacteristic:field error:nil];
    expect(r, bytes);
    Reply *retry = io(nil);
    id<CBPeripheralDelegate> owner = discover();
    [previous peripheral:peripheral didUpdateValueForCharacteristic:field error:problem(1)];
    CHECK(!retry.count && peripheral.reads == 2);
    field.value = [NSData data];
    [owner peripheral:peripheral didUpdateValueForCharacteristic:field error:nil];
    expect(retry, @[]);
    for (int fail = 0; fail < 9; ++fail) {
        unsigned prior = peripheral.writes;
        maxBytes = fail == 0 ? 2 : 64;
        field.properties = fail == 1 ? CBCharacteristicPropertyRead : CBCharacteristicPropertyWrite | CBCharacteristicPropertyRead;
        throwWrite = fail == 2;
        BOOL read = fail == 4 || fail == 5;
        r = io(read ? nil : bytes);
        owner = peripheral.delegate;
        if (fail == 6) [owner peripheral:peripheral didDiscoverServices:problem(1)];
        else if (fail == 7) {
            [owner peripheral:peripheral didDiscoverServices:nil];
            [owner peripheral:peripheral didDiscoverCharacteristicsForService:service error:problem(1)];
        } else if (fail == 8) {
            peripheral.services = @[];
            [owner peripheral:peripheral didDiscoverServices:nil];
            peripheral.services = @[service];
        } else {
            discover();
            if (fail == 3) [owner peripheral:peripheral didWriteValueForCharacteristic:field error:problem(1)];
            if (read) {
                field.value = fail == 4 ? nil : peripheral.sent;
                [owner peripheral:peripheral didUpdateValueForCharacteristic:field error:fail == 5 ? problem(1) : nil];
            }
        }
        CHECK(r.count == 1 && !r.value && r.error && peripheral.writes == prior + (fail == 3));
    }
    throwDiscover = YES;
    reject(io(nil), @"unavailable");
    throwDiscover = NO;
    drain();
    r = io(nil);
    owner = discover();
    fire(15);
    reject(r, @"timed out");
    expect(call(@"state", @{}), @"disconnected");
    connectNow();
    retry = io(bytes);
    [owner peripheral:peripheral didDiscoverServices:nil];
    [owner peripheral:peripheral didUpdateValueForCharacteristic:field error:nil];
    CHECK(!retry.count);
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
    reject(retry, @"disconnected");
    CHECK(!peripheral.delegate && peripheral.state == CBPeripheralStateDisconnected);
    drain();
    state(CBManagerStatePoweredOff);
    reject(call(@"requestEnable", @{}), @"Settings");
    reject(call(@"scan", @{@"seconds":@1}), @"enable");
    bluetoothPermission = CBManagerAuthorizationDenied;
    state(CBManagerStateUnauthorized);
    expect(call(@"authorize", @{}), @NO);
    state(CBManagerStateUnsupported);
    expect(call(@"available", @{}), @NO);
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(call(@"authorize", @{}), @"active");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
    NSDictionary *valid = purposes;
    purposes = @{};
    reject(call(@"authorize", @{}), @"NSBluetoothAlwaysUsageDescription");
    purposes = valid;
    bluetoothPermission = CBManagerAuthorizationNotDetermined;
    state(CBManagerStateUnknown);
    r = call(@"authorize", @{});
    CBCentralManager *old = manager;
    id<CBCentralManagerDelegate> delegate = manager.delegate;
    CHECK(!r.count);
    // The timer of the completed denial must not expire this retry.
    fire(60);
    CHECK(!r.count && old.delegate == delegate);
    fire(60);
    reject(r, @"timed out");
    CHECK(!old.delegate);
    throwManager = YES;
    reject(call(@"authorize", @{}), @"unavailable");
    throwManager = NO;
    r = call(@"authorize", @{});
    CHECK(manager != old && !r.count);
    old.state = CBManagerStatePoweredOn;
    [delegate centralManagerDidUpdateState:old];
    CHECK(!r.count);
    bluetoothPermission = CBManagerAuthorizationAllowedAlways;
    state(CBManagerStatePoweredOn);
    expect(r, @YES);
    drain();
    expect(start(NO), @YES);
    connected();
    drain();
    expect(call(@"state", @{}), @"connected");
    expect(call(@"disconnect", @{}), @YES);
    CHECK(!peripheral.delegate);
}
