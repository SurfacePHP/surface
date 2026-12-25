#define AVLayerVideoGravityResizeAspectFill @"fill"
#define AVMetadataObjectTypeQRCode @"QR"
#define AVMetadataObjectTypeEAN8Code @"EAN8"
#define AVMetadataObjectTypeEAN13Code @"EAN13"
#define AVMetadataObjectTypeCode128Code @"128"
#define AVMetadataObjectTypeCode39Code @"39"
#define AVMetadataObjectTypeUPCECode @"UPCE"
#define AVMetadataObjectTypePDF417Code @"PDF417"
#define AVMetadataObjectTypeDataMatrixCode @"DataMatrix"
#define AVMetadataObjectTypeAztecCode @"Aztec"
#define AVCaptureSessionRuntimeErrorNotification @"RuntimeError"
#define AVCaptureSessionWasInterruptedNotification @"CaptureInterrupted"
static BOOL noInput, refuseInput, refuseOutput, noStart, raiseStart, raiseTypes;
static NSArray *availableCodes;

@interface AVCaptureDeviceInput : NSObject
@end
@implementation AVCaptureDeviceInput
+ (instancetype)deviceInputWithDevice:(AVCaptureDevice *)device error:(NSError **)error {
    CHECK(device == captureDevice);
    if (noInput && error) *error = problem(4);
    return noInput ? nil : [self new];
}
@end

@interface AVCaptureConnection : NSObject
@property(nonatomic) CGFloat videoRotationAngle;
@end
@implementation AVCaptureConnection
- (BOOL)isVideoRotationAngleSupported:(CGFloat)angle { return fmod(angle, 90) == 0; }
@end

@interface AVMetadataObject : NSObject
@property(nonatomic, copy) NSString *type;
@end
@implementation AVMetadataObject
@end
@interface AVMetadataMachineReadableCodeObject : AVMetadataObject
@property(nonatomic, copy) NSString *stringValue;
@end
@implementation AVMetadataMachineReadableCodeObject
@end

@interface AVCaptureOutput : NSObject
@end
@implementation AVCaptureOutput
@end
@protocol AVCaptureMetadataOutputObjectsDelegate <NSObject>
- (void)captureOutput:(AVCaptureOutput *)output didOutputMetadataObjects:(NSArray<AVMetadataObject *> *)objects
       fromConnection:(AVCaptureConnection *)connection;
@end
@interface AVCaptureMetadataOutput : AVCaptureOutput
@property(nonatomic, weak) id<AVCaptureMetadataOutputObjectsDelegate> delegate;
@property(nonatomic, copy) NSArray *metadataObjectTypes;
@property(nonatomic, readonly) NSArray *availableMetadataObjectTypes;
@end
@implementation AVCaptureMetadataOutput
@synthesize metadataObjectTypes = _metadataObjectTypes;
- (NSArray *)availableMetadataObjectTypes { return availableCodes; }
- (void)setMetadataObjectsDelegate:(id)delegate queue:(NSObject *)queue {
    CHECK(!delegate || queue == mainQueue);
    self.delegate = delegate;
}
- (void)setMetadataObjectTypes:(NSArray *)types {
    if (raiseTypes) [NSException raise:@"Types" format:@"Unavailable"];
    for (NSString *type in types) CHECK([availableCodes containsObject:type]);
    _metadataObjectTypes = [types copy];
}
@end

@interface AVCaptureSession : NSObject
@property(nonatomic) BOOL running;
@property(nonatomic) unsigned starts, stops;
@property(nonatomic, strong) AVCaptureDeviceInput *input;
@property(nonatomic, strong) AVCaptureMetadataOutput *output;
@end
static AVCaptureSession *lastSession;
@implementation AVCaptureSession
- (BOOL)canAddInput:(AVCaptureDeviceInput *)input { return input && !refuseInput; }
- (BOOL)canAddOutput:(AVCaptureOutput *)output { return self.input && output && !refuseOutput; }
- (void)addInput:(AVCaptureDeviceInput *)input { self.input = input; }
- (void)addOutput:(AVCaptureMetadataOutput *)output { self.output = output; lastSession = self; }
- (void)startRunning {
    CHECK(currentQueue != mainQueue && self.input && self.output && self.output.delegate);
    CHECK(++self.starts == 1);
    if (raiseStart) [NSException raise:@"Start" format:@"Cannot start"];
    self.running = !noStart;
}
- (void)stopRunning {
    CHECK(currentQueue != mainQueue && ++self.stops == 1);
    self.running = NO;
}
@end

@interface AVCaptureVideoPreviewLayer : CALayer
@property(nonatomic, copy) NSString *videoGravity;
@property(nonatomic, strong) AVCaptureConnection *connection;
@property(nonatomic, strong) AVCaptureSession *session;
@end
@implementation AVCaptureVideoPreviewLayer
+ (instancetype)layerWithSession:(AVCaptureSession *)session {
    AVCaptureVideoPreviewLayer *preview = [self new];
    preview.connection = [AVCaptureConnection new];
    preview.session = session;
    return preview;
}
@end
