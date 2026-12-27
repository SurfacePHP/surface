import android.app.Activity;
import android.os.Handler;
import com.google.android.gms.ads.*;
import com.google.android.gms.ads.interstitial.*;
import com.google.android.gms.ads.rewarded.*;
import dev.surfacephp.plugins.admob.AdMob;
import java.util.function.Consumer;
import org.json.JSONObject;

/** Test-only provider callbacks. Run via tests/admob-callbacks.php. */
public final class AdMobCallbacks {
    static final AdMob ads = new AdMob();
    static final Activity host = new Activity();
    static int requests, completions;

    static final class Result implements Consumer<JSONObject> {
        JSONObject answer;
        @Override public void accept(JSONObject value) {
            if (answer != null) throw new AssertionError("Duplicate callback");
            ++completions;
            answer = value;
        }
        void error(String reason) {
            assert Boolean.FALSE.equals(answer.opt("ok")) && !answer.has("value");
            assert answer.opt("error").toString().contains(reason) : answer.opt("error");
        }
        Object value() {
            assert Boolean.TRUE.equals(answer.opt("ok")) && !answer.has("error");
            return answer.opt("value");
        }
        void ok() { assert Boolean.TRUE.equals(value()); }
    }

    static Result start(String op) {
        ++requests;
        Result out = new Result();
        ads.call(host, op, new JSONObject(), out);
        return out;
    }

    public static void main(String[] args) {
        start("banner").error("Initialize");
        MobileAds.fail = true;
        start("initialize").error("failed");
        MobileAds.fail = false;
        Result init = start("initialize");
        Consumer<Object> stale = MobileAds.initialized;
        start("initialize").error("in progress");
        Handler.fire(45000);
        init.error("timed out");
        Result again = start("initialize");
        stale.accept(null);
        assert again.answer == null;
        MobileAds.initialized.accept(null);
        again.error("failed");
        Result retry = start("initialize");
        MobileAds.initialized.accept(new Object());
        MobileAds.initialized.accept(null);
        retry.ok();
        start("initialize").ok();
        start("unknown").error("Unknown");
        Handler.idle();

        Result first = start("banner");
        AdView obsolete = host.content.view;
        Result next = start("banner");
        first.error("replaced");
        obsolete.listener.onAdLoaded();
        assert next.answer == null && obsolete.destroyed;
        host.content.view.listener.onAdLoaded();
        next.ok();
        Handler.idle();
        ads.onHostStopped();
        assert host.content.view == null;
        Result timeout = start("banner");
        Handler.fire(45000);
        timeout.error("timed out");
        Result failed = start("banner");
        host.content.view.listener.onAdFailedToLoad(new LoadAdError());
        failed.error("load failed: 2");
        AdView.fail = true;
        start("banner").error("Cannot load");
        AdView.fail = false;
        Result pending = start("banner");
        start("hideBanner").ok();
        pending.error("dismissed");
        start("hideBanner").ok();
        Handler.idle();

        Result interrupted = start("interstitial");
        InterstitialAdLoadCallback old = InterstitialAd.result;
        start("rewarded").error("already pending");
        ads.onHostStopped();
        interrupted.error("stopped");
        Result current = start("interstitial");
        InterstitialAd ad = new InterstitialAd();
        old.onAdLoaded(ad);
        assert !ad.visible;
        InterstitialAd.result.onAdLoaded(ad);
        InterstitialAd.result.onAdFailedToLoad(new LoadAdError());
        ads.onHostStopped();
        assert ad.visible && current.answer == null;
        ad.callback.onAdDismissedFullScreenContent();
        ad.callback.onAdDismissedFullScreenContent();
        current.ok();
        Result hidden = start("interstitial");
        host.focus = false;
        InterstitialAd.result.onAdLoaded(new InterstitialAd());
        hidden.error("not visible");
        host.focus = true;
        Result badShow = start("interstitial");
        InterstitialAd.fail = true;
        InterstitialAd.result.onAdLoaded(new InterstitialAd());
        badShow.error("Cannot present");
        start("interstitial").error("Cannot load");
        InterstitialAd.fail = false;
        Handler.idle();

        Result slow = start("rewarded");
        Handler.fire(45000);
        slow.error("timed out");
        RewardedAd invisible = new RewardedAd();
        RewardedAd.result.onAdLoaded(invisible);
        assert !invisible.visible;
        for (int i = 0; i < 10; i++) {
            Result response = start("rewarded");
            RewardedAd reward = new RewardedAd();
            RewardedAd.result.onAdLoaded(reward);
            assert reward.visible;
            if (i == 0) {
                reward.callback.onAdFailedToShowFullScreenContent(new AdError());
                response.error("presentation failed: 2");
            } else if (i == 1) {
                reward.reward.accept(new RewardItem());
                Handler.fire(225000);
                response.error("timed out");
            } else if (i == 9) {
                ads.onHostDestroyed();
                response.error("destroyed");
            } else if (i >= 4) {
                int variant = i;
                RewardItem item = new RewardItem() {
                    @Override public String getType() {
                        if (variant == 5) return null;
                        if (variant == 6) return "  ";
                        if (variant == 7) throw new IllegalStateException("Private");
                        return "test";
                    }
                    @Override public int getAmount() { return variant == 8 ? -1 : 1; }
                };
                reward.reward.accept(i == 4 ? null : item);
                reward.reward.accept(new RewardItem());
                reward.callback.onAdDismissedFullScreenContent();
                response.error("reward");
            } else {
                if (i == 3) {
                    reward.reward.accept(new RewardItem());
                    reward.reward.accept(null);
                }
                reward.callback.onAdDismissedFullScreenContent();
                JSONObject item = (JSONObject) response.value();
                assert Boolean.valueOf(i == 3).equals(item.opt("earned"));
                if (i == 3) assert item.opt("amount").equals(2) && item.opt("type").equals("demo");
                else assert !item.has("amount") && !item.has("type");
            }
            reward.callback.onAdDismissedFullScreenContent();
            Handler.idle();
        }
        Result abandoned = start("initialize");
        ads.onHostDestroyed();
        MobileAds.initialized.accept(null);
        abandoned.error("destroyed");
        Handler.idle();
        assert requests == completions;
        System.out.println(requests + " AdMob operations, exactly one completion each, no pending deadlines");
    }
}
