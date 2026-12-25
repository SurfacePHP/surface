@class CBCentralManager, CBPeripheral, CBCharacteristic, CBService;
typedef NSInteger CBManagerState;
typedef NSInteger CBManagerAuthorization;
typedef NSInteger CBPeripheralState;
typedef NSInteger CBCharacteristicWriteType;
enum {
    CBManagerStateUnknown, CBManagerStateResetting, CBManagerStateUnsupported,
    CBManagerStateUnauthorized, CBManagerStatePoweredOff, CBManagerStatePoweredOn
};
enum {
    CBManagerAuthorizationNotDetermined, CBManagerAuthorizationRestricted,
    CBManagerAuthorizationDenied, CBManagerAuthorizationAllowedAlways
};
enum { CBPeripheralStateDisconnected, CBPeripheralStateConnecting, CBPeripheralStateConnected,
       CBPeripheralStateDisconnecting };
enum { CBCharacteristicPropertyRead = 2, CBCharacteristicPropertyWrite = 8, CBCharacteristicWriteWithResponse = 0 };
#define CBAdvertisementDataLocalNameKey @"name"
#define CBAdvertisementDataIsConnectable @"connectable"
#define CBCentralManagerOptionShowPowerAlertKey @"powerAlert"

@protocol CBCentralManagerDelegate <NSObject>
- (void)centralManagerDidUpdateState:(CBCentralManager *)central;
- (void)centralManager:(CBCentralManager *)central didDiscoverPeripheral:(CBPeripheral *)peer
     advertisementData:(NSDictionary *)data RSSI:(NSNumber *)rssi;
- (void)centralManager:(CBCentralManager *)central didConnectPeripheral:(CBPeripheral *)peer;
- (void)centralManager:(CBCentralManager *)central didFailToConnectPeripheral:(CBPeripheral *)peer error:(NSError *)error;
- (void)centralManager:(CBCentralManager *)central didDisconnectPeripheral:(CBPeripheral *)peer error:(NSError *)error;
@end
@protocol CBPeripheralDelegate <NSObject>
- (void)peripheral:(CBPeripheral *)peer didDiscoverServices:(NSError *)error;
- (void)peripheral:(CBPeripheral *)peer didDiscoverCharacteristicsForService:(CBService *)service error:(NSError *)error;
- (void)peripheral:(CBPeripheral *)peer didUpdateValueForCharacteristic:(CBCharacteristic *)field error:(NSError *)error;
- (void)peripheral:(CBPeripheral *)peer didWriteValueForCharacteristic:(CBCharacteristic *)field error:(NSError *)error;
@end

@interface CBUUID : NSObject
@property(nonatomic, copy) NSString *UUIDString;
@end
@implementation CBUUID
+ (instancetype)UUIDWithString:(NSString *)s {
    CBUUID *uuid = [self new];
    uuid.UUIDString = s.uppercaseString;
    return uuid;
}
- (BOOL)isEqual:(id)other {
    return [other isKindOfClass:CBUUID.class] && [self.UUIDString isEqual:[other UUIDString]];
}
- (NSUInteger)hash { return self.UUIDString.hash; }
@end
@interface CBCharacteristic : NSObject
@property(nonatomic, strong) CBUUID *UUID;
@property(nonatomic) NSUInteger properties;
@property(nonatomic, copy) NSData *value;
@end
@implementation CBCharacteristic
@end
@interface CBService : NSObject
@property(nonatomic, strong) CBUUID *UUID;
@property(nonatomic, copy) NSArray<CBCharacteristic *> *characteristics;
@end
@implementation CBService
@end

static BOOL throwManager, throwScan, throwConnect, throwDiscover, throwWrite;
static NSUInteger maxBytes = 64;
@interface CBPeripheral : NSObject
@property(nonatomic, weak) id<CBPeripheralDelegate> delegate;
@property(nonatomic, strong) NSUUID *identifier;
@property(nonatomic) CBPeripheralState state;
@property(nonatomic, copy) NSString *name;
@property(nonatomic, copy) NSArray<CBService *> *services;
@property(nonatomic, copy) NSData *sent;
@property(nonatomic) unsigned servicesCalls, fieldCalls, reads, writes;
@end
@implementation CBPeripheral
- (void)discoverServices:(NSArray<CBUUID *> *)services {
    CHECK(currentQueue == mainQueue && self.delegate && services.count == 1);
    CHECK([services.firstObject.UUIDString isEqual:@"1800"]);
    if (throwDiscover) [NSException raise:@"Provider" format:@"Discovery"];
    ++self.servicesCalls;
}
- (void)discoverCharacteristics:(NSArray<CBUUID *> *)fields forService:(CBService *)service {
    CHECK(self.delegate && service == self.services.firstObject && fields.count == 1);
    CHECK([fields.firstObject.UUIDString isEqual:@"2A00"]);
    ++self.fieldCalls;
}
- (NSUInteger)maximumWriteValueLengthForType:(CBCharacteristicWriteType)type {
    CHECK(type == CBCharacteristicWriteWithResponse);
    return maxBytes;
}
- (void)writeValue:(NSData *)data forCharacteristic:(CBCharacteristic *)field type:(CBCharacteristicWriteType)type {
    CHECK(self.delegate && type == CBCharacteristicWriteWithResponse && field == self.services[0].characteristics[0]);
    CHECK(data.length <= maxBytes && (field.properties & CBCharacteristicPropertyWrite));
    if (throwWrite) [NSException raise:@"Provider" format:@"Write"];
    self.sent = data;
    ++self.writes;
}
- (void)readValueForCharacteristic:(CBCharacteristic *)field {
    CHECK(self.delegate && field == self.services[0].characteristics[0] && (field.properties & CBCharacteristicPropertyRead));
    ++self.reads;
}
@end

@interface CBCentralManager : NSObject
@property(nonatomic, weak) id<CBCentralManagerDelegate> delegate;
@property(nonatomic) CBManagerState state;
@property(nonatomic) BOOL isScanning;
@property(nonatomic) unsigned scans, stops, connections, cancellations;
@end
static CBCentralManager *manager;
static CBManagerAuthorization bluetoothPermission;
static CBPeripheral *peripheral;
@implementation CBCentralManager
+ (CBManagerAuthorization)authorization { return bluetoothPermission; }
- (instancetype)initWithDelegate:(id)delegate queue:(NSObject *)queue options:(NSDictionary *)options {
    CHECK(delegate && queue == mainQueue && [options[@"powerAlert"] isEqual:@NO]);
    if (throwManager) [NSException raise:@"Provider" format:@"Unable to create a manager"];
    if ((self = [super init])) {
        self.delegate = delegate;
        manager = self;
    }
    return self;
}
- (void)scanForPeripheralsWithServices:(NSArray *)services options:(NSDictionary *)options {
    CHECK(!self.isScanning && self.state == CBManagerStatePoweredOn);
    if (throwScan) [NSException raise:@"Provider" format:@"Scan"];
    ++self.scans;
    self.isScanning = YES;
}
- (void)stopScan {
    CHECK(self.isScanning);
    ++self.stops;
    self.isScanning = NO;
}
- (NSArray *)retrievePeripheralsWithIdentifiers:(NSArray *)identifiers {
    return [identifiers.firstObject isEqual:peripheral.identifier] ? @[peripheral] : @[];
}
- (void)connectPeripheral:(CBPeripheral *)peer options:(NSDictionary *)options {
    CHECK(peer == peripheral && peer.state == CBPeripheralStateDisconnected);
    if (throwConnect) [NSException raise:@"Provider" format:@"Connection"];
    peer.state = CBPeripheralStateConnecting;
    ++self.connections;
}
- (void)cancelPeripheralConnection:(CBPeripheral *)peer {
    CHECK(!peer.delegate);
    peer.state = CBPeripheralStateDisconnected;
    ++self.cancellations;
}
@end
