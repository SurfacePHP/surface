package dev.surfacephp.plugins.admob;

import android.app.Activity;
import android.os.Handler;
import android.os.Looper;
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
    private static final long LOAD_TIMEOUT = 45_000;
    private final Handler main = new Handler(Looper.getMainLooper());
    private boolean ready;
    private long generation;
    private Consumer<JSONObject> initializing;
    private final Runnable initTimeout = () -> initialized("AdMob initialization timed out");
    private AdView banner;
    private Consumer<JSONObject> loadingBanner;
    private final Runnable bannerTimeout = () -> removeBanner("Banner load timed out");
    private Presentation active;

    private static JSONObject result(Object value, String error) {
        try {
            return new JSONObject().put("ok", error == null)
                .put(error == null ? "value" : "error", error == null ? value : error);
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }

    private void initialized(String error) {
        Consumer<JSONObject> done = initializing;
        if (done == null) return;
        main.removeCallbacks(initTimeout);
        initializing = null;
        ready = error == null;
        done.accept(result(ready, error));
    }

    @Override public void call(Activity host, String op, JSONObject args, Consumer<JSONObject> done) {
        if (host.isFinishing() || host.isDestroyed()) {
            done.accept(result(null, "Activity is no longer available"));
            return;
        }
        if (op.equals("initialize")) {
            if (ready || initializing != null) {
                done.accept(result(ready, ready ? null : "AdMob initialization in progress"));
                return;
            }
            initializing = done;
            long token = ++generation;
            main.postDelayed(initTimeout, LOAD_TIMEOUT);
            try {
                MobileAds.initialize(host.getApplicationContext(), status -> main.post(() -> {
                    if (generation == token) initialized(status == null ? "AdMob initialization failed" : null);
                }));
            } catch (RuntimeException | LinkageError error) {
                initialized("AdMob initialization failed");
            }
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
        if (!op.equals("banner") && !op.equals("rewarded") && !op.equals("interstitial")) {
            done.accept(result(null, "Unknown AdMob operation"));
            return;
        }
        if (args.has("unit") && !(args.opt("unit") instanceof String)) {
            done.accept(result(null, "Invalid AdMob unit ID"));
            return;
        }
        String unit = args.optString("unit", DEMO + (op.equals("banner") ? "6300978111"
            : op.equals("interstitial") ? "1033173712" : "5224354917"));
        if (!unit.matches("ca-app-pub-[0-9]{16}/[0-9]{10}")) {
            done.accept(result(null, "Invalid AdMob unit ID"));
            return;
        }
        AdRequest request;
        try {
            request = new AdRequest.Builder().build();
        } catch (RuntimeException | LinkageError error) {
            done.accept(result(null, "Cannot create ad request"));
            return;
        }
        if (op.equals("banner")) {
            removeBanner("Banner replaced");
            AdView view;
            try {
                view = new AdView(host);
            } catch (RuntimeException | LinkageError error) {
                done.accept(result(null, "Cannot create banner"));
                return;
            }
            banner = view;
            loadingBanner = done;
            main.postDelayed(bannerTimeout, LOAD_TIMEOUT);
            try {
                showBanner(host, view, unit, request, done);
            } catch (RuntimeException | LinkageError error) {
                if (banner == view) removeBanner("Cannot load banner");
            }
            return;
        }
        if (active != null) {
            done.accept(result(null, "A fullscreen ad is already pending"));
            return;
        }
        Presentation current = new Presentation(done, op.equals("rewarded"));
        active = current;
        main.postDelayed(current.timeout, LOAD_TIMEOUT);
        try {
            loadFullscreen(host, unit, request, current);
        } catch (RuntimeException | LinkageError error) {
            current.finish("Cannot load fullscreen ad");
        }
    }

    private void showBanner(Activity host, AdView view, String unit, AdRequest request, Consumer<JSONObject> done) {
        view.setAdSize(AdSize.BANNER);
        view.setAdUnitId(unit);
        view.setAdListener(new AdListener() {
            @Override public void onAdLoaded() {
                if (banner == view && loadingBanner != null) {
                    main.removeCallbacks(bannerTimeout);
                    loadingBanner = null;
                    done.accept(result(true, null));
                }
            }
            @Override public void onAdFailedToLoad(LoadAdError error) {
                if (banner == view && loadingBanner != null) removeBanner(failure("Banner load failed", error));
            }
        });
        FrameLayout.LayoutParams layout = new FrameLayout.LayoutParams(-2, -2,
            Gravity.BOTTOM | Gravity.CENTER_HORIZONTAL);
        WindowInsets insets = host.getWindow().getDecorView().getRootWindowInsets();
        if (insets != null) layout.bottomMargin = insets.getInsets(WindowInsets.Type.systemBars()).bottom;
        host.addContentView(view, layout);
        view.loadAd(request);
    }

    private static String failure(String message, AdError error) {
        return error == null ? message : message + ": " + error.getCode();
    }

    private void loadFullscreen(Activity host, String unit, AdRequest request, Presentation current) {
        if (current.rewarded) {
            RewardedAd.load(host, unit, request, new RewardedAdLoadCallback() {
                @Override public void onAdFailedToLoad(LoadAdError error) {
                    if (!current.showing) current.finish(failure("Rewarded ad load failed", error));
                }
                @Override public void onAdLoaded(RewardedAd ad) {
                    current.present(host, () -> {
                        ad.setFullScreenContentCallback(current);
                        ad.show(host, current::earn);
                    });
                }
            });
        } else {
            InterstitialAd.load(host, unit, request, new InterstitialAdLoadCallback() {
                @Override public void onAdFailedToLoad(LoadAdError error) {
                    if (!current.showing) current.finish(failure("Interstitial load failed", error));
                }
                @Override public void onAdLoaded(InterstitialAd ad) {
                    current.present(host, () -> {
                        ad.setFullScreenContentCallback(current);
                        ad.show(host);
                    });
                }
            });
        }
    }

    private final class Presentation extends FullScreenContentCallback {
        final Consumer<JSONObject> done;
        final boolean rewarded;
        final Runnable timeout = () -> finish("Fullscreen ad timed out");
        boolean showing;
        boolean invalidReward;
        String rewardType;
        int amount;

        Presentation(Consumer<JSONObject> done, boolean rewarded) {
            this.done = done;
            this.rewarded = rewarded;
        }

        void present(Activity host, Runnable show) {
            if (active != this || showing) return;
            if (host.isFinishing() || host.isDestroyed() || !host.hasWindowFocus()) {
                finish("Activity is not visible");
                return;
            }
            showing = true;
            main.removeCallbacks(timeout);
            main.postDelayed(timeout, 225_000);
            try {
                show.run();
            } catch (RuntimeException | LinkageError error) {
                finish("Cannot present fullscreen ad");
            }
        }

        @Override public void onAdFailedToShowFullScreenContent(AdError error) {
            finish(failure("Fullscreen presentation failed", error));
        }
        @Override public void onAdDismissedFullScreenContent() { finish(null); }

        void earn(RewardItem item) {
            if (active != this || !showing || invalidReward || rewardType != null) return;
            try {
                String type = item == null ? null : item.getType();
                if (type != null && !type.trim().isEmpty() && type.indexOf('\0') == -1) {
                    amount = item.getAmount();
                    if (amount > 0) {
                        rewardType = type;
                        return;
                    }
                }
            } catch (RuntimeException | LinkageError error) {
                // Report malformed provider data only when the ad is dismissed.
            }
            invalidReward = true;
        }

        void finish(String error) {
            if (active != this) return;
            active = null;
            main.removeCallbacks(timeout);
            try {
                if (error == null && invalidReward) error = "Invalid ad reward";
                JSONObject value = new JSONObject().put("earned", rewardType != null);
                if (rewardType != null) value.put("amount", amount).put("type", rewardType);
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
        main.removeCallbacks(bannerTimeout);
        Consumer<JSONObject> pending = loadingBanner;
        loadingBanner = null;
        try {
            try {
                if (old.getParent() instanceof ViewGroup) ((ViewGroup) old.getParent()).removeView(old);
            } finally {
                old.destroy();
            }
        } catch (RuntimeException | LinkageError error) {
            // A failed teardown must not prevent Activity destruction or a retry.
            reason = "Cannot release banner";
        } finally {
            if (pending != null) pending.accept(result(null, reason));
        }
    }

    @Override public void onHostStopped() {
        // The SDK's fullscreen Activity also stops the host. Keep its dismissal
        // callback alive, but never open a late load after leaving the app.
        if (active != null && !active.showing) active.finish("Activity stopped");
        removeBanner("Activity stopped");
    }

    public void onHostDestroyed() {
        ++generation;
        ready = false;
        initialized("Activity destroyed");
        if (active != null) active.finish("Activity destroyed");
        removeBanner("Activity destroyed");
    }
}
