package dev.surfacephp.fixture;

import android.app.Activity;
import android.os.Bundle;
import android.util.Log;

public final class TestMap extends Activity {
    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        String uri = getIntent().getDataString();
        if ("geo:48.85837,2.29448?q=48.85837%2C2.29448(Tour%20Eiffel)".equals(uri)) {
            Log.i("SurfaceFixture", "Pin verified");
        } else if ("geo:0,0?q=A%20%26%20B".equals(uri)) {
            Log.i("SurfaceFixture", "Query verified");
        } else if ("https://www.google.com/maps/dir/?api=1&destination=48.85837%2C2.29448".equals(uri)) {
            Log.i("SurfaceFixture", "Route verified");
        } else if ("https://play.google.com/store/apps/details?id=dev.surfacephp.actions".equals(uri)) {
            Log.i("SurfaceFixture", "Store link verified");
        }
        finish();
    }
}
