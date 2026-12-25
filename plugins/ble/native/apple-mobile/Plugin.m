#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#import <CoreBluetooth/CoreBluetooth.h>

// A fresh delegate owns each discovery and transfer. A delayed callback
// from an earlier request cannot be used to start a second write.
@interface SurfaceGATT : NSObject <CBPeripheralDelegate>
@property(nonatomic, weak) CBPeripheral *peer;
@property(nonatomic, strong) CBUUID *service, *field;
@property(nonatomic, strong) CBService *selected;
@property(nonatomic, strong) CBCharacteristic *active;
@property(nonatomic, copy) NSData *bytes;
@property(nonatomic, copy) SurfaceCompletion reply;
@end

@implementation SurfaceGATT
- (void)peripheral:(CBPeripheral *)peer didDiscoverServices:(NSError *)error {
    if (peer != self.peer || peer.delegate != self || self.selected) return;
    if (!error) for (CBService *service in peer.services) {
        if (![service.UUID isEqual:self.service]) continue;
        self.selected = service;
        @try { [peer discoverCharacteristics:@[self.field] forService:service]; }
        @catch (NSException *exception) { self.reply(nil, @"GATT discovery unavailable"); }
        return;
    }
    self.reply(nil, @"GATT service not found");
}
- (void)peripheral:(CBPeripheral *)peer didDiscoverCharacteristicsForService:(CBService *)service error:(NSError *)error {
    if (peer != self.peer || peer.delegate != self || !service || service != self.selected || self.active) return;
    @try {
        if (!error) for (CBCharacteristic *field in service.characteristics) {
            if (![field.UUID isEqual:self.field]) continue;
            self.active = field;
            if (self.bytes && (field.properties & CBCharacteristicPropertyWrite) &&
                self.bytes.length <= [peer maximumWriteValueLengthForType:CBCharacteristicWriteWithResponse]) {
                [peer writeValue:self.bytes forCharacteristic:field type:CBCharacteristicWriteWithResponse]; return;
            }
            if (!self.bytes && (field.properties & CBCharacteristicPropertyRead)) {
                [peer readValueForCharacteristic:field]; return;
            }
            break;
        }
        self.reply(nil, @"Unsupported characteristic or payload size");
    } @catch (NSException *exception) {
        self.reply(nil, @"GATT transfer unavailable");
    }
}
- (void)peripheral:(CBPeripheral *)peer didUpdateValueForCharacteristic:(CBCharacteristic *)field error:(NSError *)error {
    if (peer != self.peer || peer.delegate != self || !field || field != self.active || self.bytes) return;
    NSData *value = field.value;
    if (error || ![value isKindOfClass:NSData.class] || value.length > 512) {
        self.reply(nil, @"GATT read failed"); return;
    }
    NSMutableArray *bytes = [NSMutableArray new];
    const uint8_t *data = value.bytes;
    for (NSUInteger i = 0; i < value.length; ++i) [bytes addObject:@(data[i])];
    self.reply(bytes, nil);
}
- (void)peripheral:(CBPeripheral *)peer didWriteValueForCharacteristic:(CBCharacteristic *)field error:(NSError *)error {
    if (peer == self.peer && peer.delegate == self && field && field == self.active && self.bytes)
        self.reply(error ? nil : @YES, error ? @"GATT write failed" : nil);
}
@end

@interface SurfaceBluetooth : NSObject <CBCentralManagerDelegate>
@property(nonatomic, strong) CBCentralManager *central;
@property(nonatomic, strong) CBPeripheral *peer;
@property(nonatomic, strong) NSMutableDictionary *devices;
@property(nonatomic, copy) SurfaceCompletion pending;
@property(nonatomic, copy) NSString *operation;
@property(nonatomic, strong) SurfaceGATT *transfer;
@property(nonatomic) NSUInteger generation;
@end

@implementation SurfaceBluetooth
- (void)finish:(id)value error:(NSString *)error {
    if (!self.operation) return;
    SurfaceCompletion callback = self.pending;
    self.pending = nil;
    self.operation = nil;
    self.peer.delegate = nil;
    self.transfer = nil;
    self.devices = nil;
    ++self.generation;
    if (callback) callback(error ? nil : value, error);
}
- (void)close:(NSString *)reason {
    if (self.central.isScanning) [self.central stopScan];
    CBPeripheral *peer = self.peer;
    peer.delegate = nil;
    self.peer = nil;
    if (peer && peer.state != CBPeripheralStateDisconnected) [self.central cancelPeripheralConnection:peer];
    if ([self.operation isEqual:@"authorize"]) {
        self.central.delegate = nil;
        self.central = nil;
    }
    [self finish:nil error:reason];
}
- (void)close { [self close:@"Bluetooth disconnected"]; }
- (void)background:(NSNotification *)note { [self close]; }
- (void)centralManagerDidUpdateState:(CBCentralManager *)central {
    if (central != self.central) return;
    if ([self.operation isEqualToString:@"authorize"]) {
        if (central.state == CBManagerStateUnknown || central.state == CBManagerStateResetting) return;
        BOOL allowed = CBCentralManager.authorization == CBManagerAuthorizationAllowedAlways &&
            (central.state == CBManagerStatePoweredOn || central.state == CBManagerStatePoweredOff);
        [self finish:@(allowed) error:nil];
    }
    if (central.state != CBManagerStatePoweredOn) [self close];
}
- (void)centralManager:(CBCentralManager *)central didDiscoverPeripheral:(CBPeripheral *)peer
     advertisementData:(NSDictionary *)data RSSI:(NSNumber *)rssi {
    if (central != self.central || ![self.operation isEqual:@"scan"] || !central.isScanning) return;
    NSString *address = peer.identifier.UUIDString;
    if (!address.length || !rssi) return;
    self.devices[address] = @{@"address":address, @"name":data[CBAdvertisementDataLocalNameKey] ?: peer.name ?: NSNull.null,
                              @"rssi":rssi, @"connectable":data[CBAdvertisementDataIsConnectable] ?: @NO};
}
- (void)centralManager:(CBCentralManager *)central didConnectPeripheral:(CBPeripheral *)peer {
    if (central == self.central && peer == self.peer && peer.state == CBPeripheralStateConnected &&
        [self.operation isEqualToString:@"connect"]) [self finish:@YES error:nil];
}
- (void)centralManager:(CBCentralManager *)central didFailToConnectPeripheral:(CBPeripheral *)peer error:(NSError *)error {
    if (central == self.central && peer == self.peer && [self.operation isEqual:@"connect"] &&
        peer.state == CBPeripheralStateDisconnected) [self close];
}
- (void)centralManager:(CBCentralManager *)central didDisconnectPeripheral:(CBPeripheral *)peer error:(NSError *)error {
    if (central == self.central && peer == self.peer && peer.state == CBPeripheralStateDisconnected) [self close];
}
- (void)begin:(NSString *)op completion:(SurfaceCompletion)done seconds:(NSUInteger)seconds {
    self.pending = done;
    self.operation = op;
    NSUInteger ticket = ++self.generation;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, seconds * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        if (ticket != self.generation) return;
        if ([op isEqualToString:@"scan"]) {
            if (self.central.isScanning) [self.central stopScan];
            [self finish:self.devices.allValues error:nil];
        } else {
            [self close:@"Bluetooth request timed out"];
        }
    });
}
@end

static NSUUID *bluetoothID(NSString *input) {
    if (![input isKindOfClass:NSString.class] || input.length != 36) return nil;
    NSUUID *uuid = [[NSUUID alloc] initWithUUIDString:input];
    return [uuid.UUIDString.uppercaseString isEqual:input.uppercaseString] ? uuid : nil;
}

static CBUUID *bluetoothUUID(NSString *input) {
    NSString *uuid = bluetoothID(input).UUIDString.uppercaseString;
    if (!uuid) return nil;
    if ([uuid hasSuffix:@"-0000-1000-8000-00805F9B34FB"]) {
        uuid = [uuid substringToIndex:8];
        if ([uuid hasPrefix:@"0000"]) uuid = [uuid substringFromIndex:4];
    }
    return [CBUUID UUIDWithString:uuid];
}

static BOOL bluetoothInteger(NSNumber *number, NSInteger min, NSInteger max) {
    return [number isKindOfClass:NSNumber.class] &&
        CFGetTypeID((__bridge CFTypeRef)number) != CFBooleanGetTypeID() &&
        number.doubleValue == number.integerValue && number.integerValue >= min && number.integerValue <= max;
}
#endif

SURFACE_APPLE_PLUGIN(ble, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    static SurfaceBluetooth *ble;
    if (!ble) {
        ble = [SurfaceBluetooth new];
        [NSNotificationCenter.defaultCenter addObserver:ble selector:@selector(background:)
            name:UIApplicationDidEnterBackgroundNotification object:nil];
        [NSNotificationCenter.defaultCenter addObserver:ble selector:@selector(background:)
            name:UIApplicationWillTerminateNotification object:nil];
    }
    if ([op isEqualToString:@"available"]) {
        BOOL available = !TARGET_OS_SIMULATOR && ble.central.state != CBManagerStateUnsupported;
        done(@(available), nil); return;
    }
    if ([op isEqualToString:@"state"]) {
        done(ble.peer.state == CBPeripheralStateConnected ? @"connected" :
             ble.peer.state == CBPeripheralStateConnecting ? @"connecting" : @"disconnected", nil); return;
    }
    if ([op isEqualToString:@"disconnect"]) { [ble close]; done(@YES, nil); return; }
    if (ble.operation) { done(nil, @"Bluetooth operation pending"); return; }
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        done(nil, @"Bluetooth requires an active app"); return;
    }
    if ([op isEqualToString:@"authorize"]) {
        NSString *purpose = [NSBundle.mainBundle objectForInfoDictionaryKey:@"NSBluetoothAlwaysUsageDescription"];
        if (![purpose isKindOfClass:NSString.class] ||
            ![purpose stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length) {
            done(nil, @"NSBluetoothAlwaysUsageDescription is required"); return;
        }
        [ble begin:op completion:done seconds:60];
        @try {
            if (ble.central) [ble centralManagerDidUpdateState:ble.central];
            else {
                ble.central = [[CBCentralManager alloc] initWithDelegate:ble queue:dispatch_get_main_queue()
                    options:@{CBCentralManagerOptionShowPowerAlertKey:@NO}];
                if (!ble.central) [ble close:@"Bluetooth unavailable"];
            }
        } @catch (NSException *exception) { [ble close:@"Bluetooth unavailable"]; }
        return;
    }
    if ([op isEqualToString:@"requestEnable"]) {
        if (ble.central.state == CBManagerStatePoweredOn) done(@YES, nil);
        else done(nil, @"Enable Bluetooth in iOS Settings");
        return;
    }
    if (ble.central.state != CBManagerStatePoweredOn ||
        CBCentralManager.authorization != CBManagerAuthorizationAllowedAlways) {
        done(nil, @"Authorize and enable Bluetooth first"); return;
    }
    if ([op isEqualToString:@"scan"]) {
        NSNumber *seconds = args[@"seconds"];
        if (!bluetoothInteger(seconds, 1, 30)) {
            done(nil, @"Invalid scan duration"); return;
        }
        ble.devices = [NSMutableDictionary new];
        [ble begin:op completion:done seconds:seconds.integerValue];
        @try { [ble.central scanForPeripheralsWithServices:nil options:nil]; }
        @catch (NSException *exception) { [ble close:@"Bluetooth scan unavailable"]; }
        return;
    }
    if ([op isEqualToString:@"connect"]) {
        NSUUID *uuid = bluetoothID(args[@"address"]);
        NSNumber *wait = args[@"wait"];
        if (!uuid || ![wait isKindOfClass:NSNumber.class] || CFGetTypeID((__bridge CFTypeRef)wait) != CFBooleanGetTypeID()) {
            done(nil, @"Invalid connection request"); return;
        }
        CBPeripheral *peer = [ble.central retrievePeripheralsWithIdentifiers:@[uuid]].firstObject;
        if (!peer || ble.peer || peer.state != CBPeripheralStateDisconnected) {
            done(nil, @"Scan first and disconnect any previous peripheral"); return;
        }
        ble.peer = peer;
        [ble begin:op completion:done seconds:15];
        @try { [ble.central connectPeripheral:peer options:nil]; }
        @catch (NSException *exception) { [ble close:@"Bluetooth connection unavailable"]; return; }
        if (!wait.boolValue && ble.pending) {
            // Keep the connection deadline even after reporting initiation.
            ble.pending = nil;
            done(@YES, nil);
        }
        return;
    }
    if (ble.peer.state != CBPeripheralStateConnected) { done(nil, @"No connected device"); return; }
    if ([op isEqualToString:@"connectedName"]) { done(ble.peer.name, nil); return; }
    SurfaceGATT *transfer = [SurfaceGATT new];
    transfer.service = bluetoothUUID(args[@"service"]);
    transfer.field = bluetoothUUID(args[@"characteristic"]);
    if (!transfer.service || !transfer.field) { done(nil, @"Invalid GATT UUID"); return; }
    if ([op isEqualToString:@"write"]) {
        NSArray *bytes = args[@"bytes"];
        if (![bytes isKindOfClass:NSArray.class] || bytes.count > 512) { done(nil, @"Invalid payload"); return; }
        NSMutableData *data = [NSMutableData new];
        for (NSNumber *number in bytes) {
            if (!bluetoothInteger(number, 0, 255)) {
                done(nil, @"Invalid byte"); return;
            }
            uint8_t value = number.unsignedCharValue;
            [data appendBytes:&value length:1];
        }
        transfer.bytes = data;
    } else if (![op isEqualToString:@"read"]) { done(nil, @"Invalid GATT operation"); return; }
    [ble begin:op completion:done seconds:15];
    ble.transfer = transfer;
    transfer.peer = ble.peer;
    __weak SurfaceGATT *owner = transfer;
    transfer.reply = ^(id value, NSString *error) {
        if (owner && ble.transfer == owner) [ble finish:value error:error];
    };
    ble.peer.delegate = transfer;
    @try { [ble.peer discoverServices:@[transfer.service]]; }
    @catch (NSException *exception) { [ble finish:nil error:@"GATT discovery unavailable"]; }
#else
    if ([op isEqual:@"available"]) done(@NO, nil);
    else done(nil, @"Bluetooth unavailable on tvOS");
#endif
})
