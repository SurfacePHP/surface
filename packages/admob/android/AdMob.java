package dev.surfacephp.plugins.admob;

import android.app.Activity;
import android.view.Gravity;
import android.view.ViewGroup;
import android.view.WindowInsets;
import android.widget.FrameLayout;
import com.google.android.gms.ads.*;
import com.google.android.gms.ads.interstitial.InterstitialAd;
import com.google.android.gms.ads.interstitial.InterstitialAdLoadCallback;
import com.google.android.gms.ads.rewarded.RewardItem;
import com.google.android.gms.ads.rewarded.RewardedAd;
import com.google.android.gms.ads.rewarded.RewardedAdLoadCallback;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;

public final class AdMob implements SurfacePlugin {
    private static final String DEMO = "ca-app-pub-3940256099942544/";
    private boolean ready, starting;
    private AdView banner;
    private Consumer<JSONObject> loadingBanner;
    private Presentation active;

    private static JSONObject result(Object value, String error) {
        try {
            return new JSONObject().put("ok", error == null)
                .put(error == null ? "value" : "error", error == null ? value : error);
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }

    @Override public void call(Activity host, String op, JSONObject args, Consumer<JSONObject> done) {
        if (op.equals("initialize")) {
            if (ready || starting) {
                done.accept(result(ready, ready ? null : "AdMob initialization in progress"));
                return;
            }
            starting = true;
            MobileAds.initialize(host.getApplicationContext(), status -> host.runOnUiThread(() -> {
                starting = false;
                ready = true;
                done.accept(result(true, null));
            }));
            return;
        }
        if (op.equals("hideBanner")) {
            removeBanner("Banner dismissed before loading");
            done.accept(result(true, null));
            return;
        }
        if (!ready) {
            done.accept(result(null, "Initialize AdMob first"));
            return;
        }
        String unit = args.optString("unit", DEMO + (op.equals("banner") ? "6300978111"
            : op.equals("interstitial") ? "1033173712" : "5224354917"));
        if (!unit.matches("ca-app-pub-[0-9]{16}/[0-9]{10}")) {
            done.accept(result(null, "Invalid AdMob unit ID"));
            return;
        }
        AdRequest request = new AdRequest.Builder().build();
        if (op.equals("banner")) {
            removeBanner("Banner replaced");
            AdView view = new AdView(host);
            view.setAdSize(AdSize.BANNER);
            view.setAdUnitId(unit);
            view.setAdListener(new AdListener() {
                @Override public void onAdLoaded() {
                    if (banner == view && loadingBanner != null) {
                        loadingBanner = null;
                        done.accept(result(true, null));
                    }
                }
                @Override public void onAdFailedToLoad(LoadAdError error) {
                    if (banner == view && loadingBanner != null) removeBanner(error.toString());
                }
            });
            FrameLayout.LayoutParams layout = new FrameLayout.LayoutParams(-2, -2,
                Gravity.BOTTOM | Gravity.CENTER_HORIZONTAL);
            WindowInsets insets = host.getWindow().getDecorView().getRootWindowInsets();
            if (insets != null) layout.bottomMargin = insets.getInsets(WindowInsets.Type.systemBars()).bottom;
            host.addContentView(view, layout);
            banner = view;
            loadingBanner = done;
            view.loadAd(request);
            return;
        }
        if (!op.equals("rewarded") && !op.equals("interstitial")) {
            done.accept(result(null, "Unknown AdMob operation"));
            return;
        }
        if (active != null) {
            done.accept(result(null, "A fullscreen ad is already pending"));
            return;
        }
        Presentation current = new Presentation(done, op.equals("rewarded"));
        active = current;
        if (current.rewarded) {
            RewardedAd.load(host, unit, request, new RewardedAdLoadCallback() {
                @Override public void onAdFailedToLoad(LoadAdError error) { current.finish(error.toString()); }
                @Override public void onAdLoaded(RewardedAd ad) {
                    if (!current.canPresent(host)) return;
                    ad.setFullScreenContentCallback(current);
                    ad.show(host, reward -> current.reward = reward);
                }
            });
        } else {
            InterstitialAd.load(host, unit, request, new InterstitialAdLoadCallback() {
                @Override public void onAdFailedToLoad(LoadAdError error) { current.finish(error.toString()); }
                @Override public void onAdLoaded(InterstitialAd ad) {
                    if (!current.canPresent(host)) return;
                    ad.setFullScreenContentCallback(current);
                    ad.show(host);
                }
            });
        }
    }

    private final class Presentation extends FullScreenContentCallback {
        final Consumer<JSONObject> done;
        final boolean rewarded;
        RewardItem reward;

        Presentation(Consumer<JSONObject> done, boolean rewarded) {
            this.done = done;
            this.rewarded = rewarded;
        }

        boolean canPresent(Activity host) {
            if (host.isFinishing() || host.isDestroyed() || !host.hasWindowFocus()) {
                finish("Activity is not visible");
            }
            return active == this;
        }

        @Override public void onAdFailedToShowFullScreenContent(AdError error) { finish(error.toString()); }
        @Override public void onAdDismissedFullScreenContent() { finish(null); }

        void finish(String error) {
            if (active != this) return;
            active = null;
            try {
                JSONObject value = new JSONObject().put("earned", reward != null);
                if (reward != null) value.put("amount", reward.getAmount()).put("type", reward.getType());
                done.accept(result(rewarded ? value : Boolean.TRUE, error));
            } catch (JSONException invalid) {
                done.accept(result(null, invalid.toString()));
            }
        }
    }

    private void removeBanner(String reason) {
        if (banner == null) return;
        AdView old = banner;
        banner = null;
        if (old.getParent() instanceof ViewGroup) ((ViewGroup) old.getParent()).removeView(old);
        old.destroy();
        if (loadingBanner != null) loadingBanner.accept(result(null, reason));
        loadingBanner = null;
    }

    @Override public void onHostStopped() { removeBanner("Activity stopped"); }
}
