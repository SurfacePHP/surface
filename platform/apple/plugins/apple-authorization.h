// Each package gives the delegate its own class name for static iOS linking.
#import <AuthenticationServices/AuthenticationServices.h>

typedef NSDictionary *(^SurfaceCredentialResult)(id);
@interface SurfaceAuthorizationSession : NSObject
    <ASAuthorizationControllerDelegate, ASAuthorizationControllerPresentationContextProviding>
@property(nonatomic, strong) ASAuthorizationController *controller;
@property(nonatomic, strong) ASPresentationAnchor anchor;
@property(nonatomic, strong) SurfacePendingOperation *operation;
@property(nonatomic, copy) SurfaceCredentialResult result;
@property(nonatomic, copy) NSString *failure;
@end

static SurfaceAuthorizationSession *authorization;

@implementation SurfaceAuthorizationSession
- (ASPresentationAnchor)presentationAnchorForAuthorizationController:(ASAuthorizationController *)controller {
    return self.anchor;
}

- (void)close:(BOOL)cancel {
    ASAuthorizationController *controller = self.controller;
    controller.delegate = nil;
    controller.presentationContextProvider = nil;
    self.controller = nil;
    self.anchor = nil;
    self.result = nil;
    if (authorization == self) authorization = nil;
    @try { if (cancel) [controller cancel]; }
    @catch (NSException *exception) {}
}

- (void)authorizationController:(ASAuthorizationController *)controller didCompleteWithError:(NSError *)error {
    dispatch_async(dispatch_get_main_queue(), ^{
        if (!controller || controller != self.controller) return;
        BOOL cancelled = [error.domain isEqual:ASAuthorizationErrorDomain] && error.code == ASAuthorizationErrorCanceled;
        [self.operation resolve:nil error:cancelled ? @"cancelled" : self.failure];
    });
}

- (void)authorizationController:(ASAuthorizationController *)controller didCompleteWithAuthorization:(ASAuthorization *)auth {
    dispatch_async(dispatch_get_main_queue(), ^{
        if (!controller || controller != self.controller) return;
        NSDictionary *value = nil;
        @try { value = self.result(auth.credential); }
        @catch (NSException *exception) { value = nil; }
        [self.operation resolve:value error:value ? nil : @"invalid_credential"];
    });
}
@end

static void surfaceAuthorize(ASAuthorizationRequest *request, NSString *failure, SurfaceCompletion done,
                             SurfaceCredentialResult extract) {
    if (authorization) { done(nil, @"busy"); return; }
#if TARGET_OS_IOS
    ASPresentationAnchor window = UIApplication.sharedApplication.applicationState == UIApplicationStateActive
        ? surface_apple_presenter().view.window : nil;
#else
    ASPresentationAnchor window = NSApp.isActive ? (NSApp.keyWindow ?: NSApp.mainWindow) : nil;
#endif
    if (!window) { done(nil, @"no_presenter"); return; }
    if (!request) { done(nil, failure); return; }
    SurfaceAuthorizationSession *session = authorization = [SurfaceAuthorizationSession new];
    session.anchor = window;
    session.result = extract;
    session.failure = failure;
    __weak SurfaceAuthorizationSession *owner = session;
    session.operation = [SurfacePendingOperation begin:^(id value, NSString *error) {
        [owner close:[error isEqual:@"timeout"] || [error isEqual:@"host_closed"]];
        done(value, error);
    } seconds:240 timeout:@"timeout"];
    @try {
        session.controller = [[ASAuthorizationController alloc] initWithAuthorizationRequests:@[request]];
        if (!session.controller) { [session.operation resolve:nil error:failure]; return; }
        session.controller.delegate = session;
        session.controller.presentationContextProvider = session;
        [session.controller performRequests];
    } @catch (NSException *exception) {
        [session.operation resolve:nil error:failure];
    }
}
