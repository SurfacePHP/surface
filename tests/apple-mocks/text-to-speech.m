static Reply *queueText(id text, id lang, id rate) {
    return call(@"speak", @{@"text":text, @"language":lang, @"rate":rate});
}
static void test(void) {
    noEngine = YES;
    expect(call(@"isSpeaking", @{}), @NO);
    expect(call(@"stop", @{}), @YES);
    reject(queueText(@"Test", @"", @1), @"unavailable");
    noEngine = NO;
    expect(queueText(@"Первая", @"ru-RU", @1), @YES);
    expect(call(@"isSpeaking", @{}), @YES);
    CHECK([engine.utterance.speechString isEqual:@"Первая"] && [engine.utterance.voice.language isEqual:@"ru-RU"]);
    CHECK(engine.utterance.rate == 0.5 && engine.speaks == 1);
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    expect(call(@"isSpeaking", @{}), @NO);
    CHECK(!engine.utterance && engine.stops == 1);
    if (failures) return;
    AVSpeechSynthesizer *previous = engine;
    expect(queueText(@"Replacement", @"", @0.1), @YES);
    CHECK(previous != engine && !previous.isSpeaking);
    CHECK(engine.utterance.rate == AVSpeechUtteranceMinimumSpeechRate && !engine.utterance.voice);
    expect(queueText(@"New", @"en-US", @4), @YES);
    CHECK(engine.utterance.rate == AVSpeechUtteranceMaximumSpeechRate && engine.stops == 1);
    for (id speed in @[@YES, @0, @0.09, @4.1, @(NAN), @(INFINITY), @"2", NSNull.null])
        reject(queueText(@"Test", @"", speed), @"Invalid");
    for (id text in @[@"", @" \n", @"embedded\0tail", @1, NSNull.null]) reject(queueText(text, @"", @1), @"Invalid");
    for (id lang in @[@" ", @"-en", @"en-", @"en--GB", @"🙂", @1, NSNull.null])
        reject(queueText(@"Test", lang, @1), @"Invalid");
    noVoice = YES;
    reject(queueText(@"Test", @"zz-ZZ", @1), @"Voice unavailable");
    noVoice = NO;
    CHECK(previous.speaks + engine.speaks == 3 && previous.stops + engine.stops == 2 &&
          [engine.utterance.speechString isEqual:@"New"]);
    failStop = YES;
    reject(call(@"stop", @{}), @"stop");
    reject(queueText(@"Ignored", @"", @1), @"stop");
    CHECK(previous.speaks + engine.speaks == 3 && previous.stops + engine.stops == 2);
    failStop = NO;
    expect(call(@"stop", @{}), @YES);
    expect(call(@"stop", @{}), @YES);
    failSpeak = YES;
    reject(queueText(@"Throw", @"", @1), @"unavailable");
    failSpeak = NO;
    expect(call(@"isSpeaking", @{}), @NO);
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(queueText(@"Ignored", @"", @1), @"active");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
    expect(queueText(@"Restart", @"zh-Hant-TW", @1.5), @YES);
    CHECK(engine.utterance.rate == 0.75 && engine.isSpeaking);
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
    expect(call(@"isSpeaking", @{}), @NO);
    reject(call(@"other", @{}), @"Invalid");
}
