#import "SurfaceApplePlugin.h"
#import <CoreMotion/CoreMotion.h>

static CMMotionManager *motion;
static SurfaceCompletion pending;
static NSUInteger generation;

static void finish(NSUInteger token, id value, NSString *error) {
    if (!pending || token != generation) return;
    [motion stopAccelerometerUpdates];
    [motion stopGyroUpdates];
    SurfaceCompletion done = pending;
    pending = nil;
    done(value, error);
}

SURFACE_APPLE_PLUGIN(sensors, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    if (!motion) {
        motion = [CMMotionManager new];
        [NSNotificationCenter.defaultCenter addObserverForName:UIApplicationDidEnterBackgroundNotification
            object:nil queue:NSOperationQueue.mainQueue usingBlock:^(NSNotification *note) {
                finish(generation, nil, @"cancelled");
            }];
    }
    if ([op isEqual:@"available"]) {
        done(@{@"accelerometer": @(motion.accelerometerAvailable), @"gyroscope": @(motion.gyroAvailable)}, nil);
        return;
    }
    if ([op isEqual:@"cancel"]) {
        BOOL active = pending != nil;
        finish(generation, nil, @"cancelled");
        done(@(active), nil);
        return;
    }
    if (pending) { done(nil, @"busy"); return; }
    BOOL accel = [args[@"sensor"] isEqual:@"accelerometer"];
    NSInteger ms = [args[@"timeoutMs"] integerValue];
    if (![op isEqual:@"read"] || (!accel && ![args[@"sensor"] isEqual:@"gyroscope"]) || ms < 100 || ms > 10000) {
        done(nil, @"invalid"); return;
    }
    if (!(accel ? motion.accelerometerAvailable : motion.gyroAvailable)) { done(nil, @"unavailable"); return; }
    NSUInteger token = ++generation;
    pending = [done copy];
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, ms * NSEC_PER_MSEC), dispatch_get_main_queue(), ^{
        finish(token, nil, @"timeout");
    });
    if (accel) {
        motion.accelerometerUpdateInterval = 0.1;
        [motion startAccelerometerUpdatesToQueue:NSOperationQueue.mainQueue
            withHandler:^(CMAccelerometerData *sample, NSError *error) {
                if (error || !sample) { finish(token, nil, @"unavailable"); return; }
                CMAcceleration a = sample.acceleration;
                // Match Android's proper acceleration: +Z on a face-up table.
                finish(token, @{@"x": @(-9.80665*a.x), @"y": @(-9.80665*a.y), @"z": @(-9.80665*a.z)}, nil);
            }];
    } else {
        motion.gyroUpdateInterval = 0.1;
        [motion startGyroUpdatesToQueue:NSOperationQueue.mainQueue
            withHandler:^(CMGyroData *sample, NSError *error) {
                if (error || !sample) { finish(token, nil, @"unavailable"); return; }
                CMRotationRate r = sample.rotationRate;
                finish(token, @{@"x": @(r.x), @"y": @(r.y), @"z": @(r.z)}, nil);
            }];
    }
})
