// Inert speech queue. No system voice is loaded and no audio is emitted.
enum { AVSpeechBoundaryImmediate = 0 };
static const float AVSpeechUtteranceMaximumSpeechRate = 1.0, AVSpeechUtteranceMinimumSpeechRate = 0.1,
    AVSpeechUtteranceDefaultSpeechRate = 0.5;
static BOOL noVoice, noEngine, failSpeak, failStop;
@interface AVSpeechSynthesisVoice : NSObject
@property(nonatomic, copy) NSString *language;
@end
@implementation AVSpeechSynthesisVoice
+ (instancetype)voiceWithLanguage:(NSString *)lang {
    if (noVoice) return nil;
    AVSpeechSynthesisVoice *voice = [self new];
    voice.language = lang;
    return voice;
}
@end
@interface AVSpeechUtterance : NSObject
@property(nonatomic, copy) NSString *speechString;
@property(nonatomic, strong) AVSpeechSynthesisVoice *voice;
@property(nonatomic) float rate;
@end
@implementation AVSpeechUtterance
+ (instancetype)speechUtteranceWithString:(NSString *)text {
    AVSpeechUtterance *phrase = [self new];
    phrase.speechString = text;
    return phrase;
}
@end
@interface AVSpeechSynthesizer : NSObject
@property(nonatomic, getter=isSpeaking) BOOL speaking;
@property(nonatomic, strong) AVSpeechUtterance *utterance;
@property(nonatomic) unsigned speaks, stops;
@end
static AVSpeechSynthesizer *engine;
@implementation AVSpeechSynthesizer
- (instancetype)init {
    if (noEngine) return nil;
    if ((self = [super init])) engine = self;
    return self;
}
- (BOOL)stopSpeakingAtBoundary:(NSInteger)boundary {
    CHECK(currentQueue == mainQueue && boundary == AVSpeechBoundaryImmediate);
    if (failStop || !self.isSpeaking) return NO;
    ++self.stops;
    self.speaking = NO;
    self.utterance = nil;
    return YES;
}
- (void)speakUtterance:(AVSpeechUtterance *)phrase {
    CHECK(currentQueue == mainQueue && phrase && !self.isSpeaking);
    if (failSpeak) [NSException raise:@"Voice" format:@"Private synthesis data"];
    ++self.speaks;
    self.speaking = YES;
    self.utterance = phrase;
}
@end
