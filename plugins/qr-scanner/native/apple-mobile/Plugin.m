#import "SurfaceApplePlugin.h"

#if TARGET_OS_IOS
#import <AVFoundation/AVFoundation.h>
#define SURFACE_PRESENTATION SurfaceScanSheet
#include "presentation.h"

@interface SurfaceScanRequest : SurfaceScanSheet
@property(nonatomic) BOOL answered;
@end

@interface SurfaceCodeScanner : UIViewController <AVCaptureMetadataOutputObjectsDelegate>
@property(nonatomic, strong) AVCaptureSession *session;
@property(nonatomic, strong) AVCaptureVideoPreviewLayer *preview;
@property(nonatomic, strong) AVCaptureMetadataOutput *output;
@property(nonatomic, strong) dispatch_queue_t queue;
@property(nonatomic, weak) SurfaceScanRequest *request;
@property(nonatomic) BOOL started;
@property(atomic) BOOL stopped;
- (void)stop;
@end

@implementation SurfaceScanRequest
- (void)detach:(UIViewController *)controller {
    [(SurfaceCodeScanner *)controller stop];
}
@end

@implementation SurfaceCodeScanner
- (void)viewDidLoad {
    [super viewDidLoad];
    self.view.backgroundColor = UIColor.blackColor;
    self.preview = [AVCaptureVideoPreviewLayer layerWithSession:self.session];
    self.preview.videoGravity = AVLayerVideoGravityResizeAspectFill;
    [self.view.layer addSublayer:self.preview];
    UIButton *cancel = [UIButton buttonWithType:UIButtonTypeSystem];
    cancel.configuration = [UIButtonConfiguration filledButtonConfiguration];
    [cancel setTitle:@"Cancel" forState:UIControlStateNormal];
    [cancel addTarget:self action:@selector(cancel) forControlEvents:UIControlEventTouchUpInside];
    cancel.translatesAutoresizingMaskIntoConstraints = NO;
    [self.view addSubview:cancel];
    [NSLayoutConstraint activateConstraints:@[
        [cancel.centerXAnchor constraintEqualToAnchor:self.view.centerXAnchor],
        [cancel.bottomAnchor constraintEqualToAnchor:self.view.safeAreaLayoutGuide.bottomAnchor constant:-24]
    ]];
}

- (void)viewDidLayoutSubviews {
    [super viewDidLayoutSubviews];
    self.preview.frame = self.view.bounds;
    UIInterfaceOrientation orientation = self.view.window.windowScene.interfaceOrientation;
    CGFloat angle = orientation == UIInterfaceOrientationLandscapeRight ? 0 :
        orientation == UIInterfaceOrientationLandscapeLeft ? 180 :
        orientation == UIInterfaceOrientationPortraitUpsideDown ? 270 : 90;
    if ([self.preview.connection isVideoRotationAngleSupported:angle])
        self.preview.connection.videoRotationAngle = angle;
}

- (void)viewDidAppear:(BOOL)animated {
    [super viewDidAppear:animated];
    if (self.started || self.stopped || !self.request.current) return;
    self.started = YES;
    AVCaptureSession *session = self.session;
    for (NSString *name in @[AVCaptureSessionRuntimeErrorNotification, AVCaptureSessionWasInterruptedNotification])
        [NSNotificationCenter.defaultCenter addObserver:self selector:@selector(interrupted:) name:name object:session];
    dispatch_async(self.queue, ^{
        if (self.stopped) return;
        @try {
            [session startRunning];
            if (session.running) return;
        } @catch (NSException *exception) {
            // Preserve the same error contract as a failed start.
        }
        dispatch_async(dispatch_get_main_queue(), ^{
            [self finish:nil error:@"Cannot start camera"];
        });
    });
}

- (void)interrupted:(NSNotification *)notification {
    BOOL failure = [notification.name isEqual:AVCaptureSessionRuntimeErrorNotification];
    dispatch_async(dispatch_get_main_queue(), ^{
        [self finish:nil error:failure ? @"Capture session lost the camera" : nil];
    });
}

- (void)stop {
    if (self.stopped) return;
    self.stopped = YES;
    [NSNotificationCenter.defaultCenter removeObserver:self];
    [self.output setMetadataObjectsDelegate:nil queue:NULL];
    self.preview.session = nil;
    self.request = nil;
    AVCaptureSession *session = self.session;
    dispatch_async(self.queue, ^{
        if (session.running) [session stopRunning];
    });
}

- (void)finish:(NSString *)code error:(NSString *)error {
    SurfaceScanRequest *request = self.request;
    if (request.sheet == self) [request finish:code error:error];
}

- (void)cancel { [self finish:nil error:nil]; }

- (void)captureOutput:(AVCaptureOutput *)output didOutputMetadataObjects:(NSArray<AVMetadataObject *> *)objects
        fromConnection:(AVCaptureConnection *)connection {
    if (self.stopped || output != self.output || !self.request.current) return;
    for (AVMetadataObject *object in objects) {
        if (![object isKindOfClass:AVMetadataMachineReadableCodeObject.class] ||
            ![self.output.metadataObjectTypes containsObject:object.type]) continue;
        NSString *text = ((AVMetadataMachineReadableCodeObject *)object).stringValue;
        if ([text isKindOfClass:NSString.class] && text.length) { [self finish:text error:nil]; return; }
    }
}
@end

static void presentScanner(BOOL barcodes, SurfaceScanRequest *request) {
    AVCaptureDevice *device = [AVCaptureDevice defaultDeviceWithMediaType:AVMediaTypeVideo];
    NSError *error = nil;
    AVCaptureDeviceInput *input = device ? [AVCaptureDeviceInput deviceInputWithDevice:device error:&error] : nil;
    if (!input) { [request finish:nil error:@"Camera unavailable"]; return; }
    AVCaptureSession *session = [AVCaptureSession new];
    AVCaptureMetadataOutput *output = [AVCaptureMetadataOutput new];
    if (![session canAddInput:input]) { [request finish:nil error:@"Camera input unavailable"]; return; }
    [session addInput:input];
    if (![session canAddOutput:output]) { [request finish:nil error:@"Code scanning unavailable"]; return; }
    [session addOutput:output];
    NSMutableArray *types = [NSMutableArray arrayWithObject:AVMetadataObjectTypeQRCode];
    if (barcodes) [types addObjectsFromArray:@[AVMetadataObjectTypeEAN8Code, AVMetadataObjectTypeEAN13Code,
        AVMetadataObjectTypeCode128Code, AVMetadataObjectTypeCode39Code, AVMetadataObjectTypeUPCECode,
        AVMetadataObjectTypePDF417Code, AVMetadataObjectTypeDataMatrixCode, AVMetadataObjectTypeAztecCode]];
    NSArray *available = output.availableMetadataObjectTypes;
    for (NSString *type in [types copy]) if (![available containsObject:type]) [types removeObject:type];
    if (!types.count) { [request finish:nil error:@"No supported code types"]; return; }
    output.metadataObjectTypes = types;
    SurfaceCodeScanner *scanner = [SurfaceCodeScanner new];
    scanner.session = session;
    scanner.output = output;
    scanner.request = request;
    scanner.queue = dispatch_queue_create("dev.surfacephp.scanner", DISPATCH_QUEUE_SERIAL);
    scanner.modalPresentationStyle = UIModalPresentationFullScreen;
    [output setMetadataObjectsDelegate:scanner queue:dispatch_get_main_queue()];
    [request present:scanner handoff:NO];
    if (!request.current) [scanner stop];
}
#endif

SURFACE_APPLE_PLUGIN(qr_scanner, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    NSNumber *barcodes = args[@"includeBarcodes"];
    if (![op isEqualToString:@"scan"] || ![barcodes isKindOfClass:NSNumber.class] ||
        CFGetTypeID((__bridge CFTypeRef)barcodes) != CFBooleanGetTypeID()) {
        done(nil, @"Invalid scan request"); return;
    }
    NSString *reason = [NSBundle.mainBundle objectForInfoDictionaryKey:@"NSCameraUsageDescription"];
    if (![reason isKindOfClass:NSString.class] ||
        ![reason stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length) {
        done(nil, @"NSCameraUsageDescription is required"); return;
    }
    if (![AVCaptureDevice defaultDeviceWithMediaType:AVMediaTypeVideo]) {
        done(nil, @"Scanning requires a device with a camera."); return;
    }
    SurfaceScanRequest *request = [SurfaceScanRequest begin:done];
    if (!request) return;
    __weak SurfaceScanRequest *owner = request;
    @try {
        [AVCaptureDevice requestAccessForMediaType:AVMediaTypeVideo completionHandler:^(BOOL granted) {
            dispatch_async(dispatch_get_main_queue(), ^{
                SurfaceScanRequest *scan = owner;
                if (!scan.current || scan.answered) return;
                scan.answered = YES;
                if (!granted) { [scan finish:nil error:@"Camera permission denied"]; return; }
                @try { presentScanner(barcodes.boolValue, scan); }
                @catch (NSException *exception) { [scan finish:nil error:@"Camera unavailable"]; }
            });
        }];
    } @catch (NSException *exception) {
        [request finish:nil error:@"Camera unavailable"];
    }
#else
    done(nil, @"QR scanning is unavailable on this platform");
#endif
})
