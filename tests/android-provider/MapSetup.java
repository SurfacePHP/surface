package dev.surfacephp.fixture;

import android.content.BroadcastReceiver;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.util.Log;

/** Only the isolated link test needs a handler for web and geo: intents. */
public final class MapSetup extends BroadcastReceiver {
    @Override public void onReceive(Context context, Intent intent) {
        context.getPackageManager().setComponentEnabledSetting(new ComponentName(context, TestMap.class),
            PackageManager.COMPONENT_ENABLED_STATE_ENABLED, PackageManager.DONT_KILL_APP);
        Log.i("SurfaceFixture", "Test links enabled");
    }
}
