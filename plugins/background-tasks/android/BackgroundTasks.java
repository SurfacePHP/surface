package dev.surfacephp.plugins.background_tasks;

import android.app.Activity;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;
import android.app.job.JobScheduler;
import android.app.job.JobInfo;
import android.content.ComponentName;
import android.content.SharedPreferences;
import android.os.PersistableBundle;
import org.json.JSONArray;

public final class BackgroundTasks implements SurfacePlugin {
    private static void reply(Consumer<JSONObject> done, Object value, String error) {
        try {
            JSONObject response = new JSONObject().put("ok", error == null);
            if (error != null) response.put("error", error);
            else response.put("value", value == null ? JSONObject.NULL : value);
            done.accept(response);
        } catch (JSONException invalid) {
            throw new IllegalStateException(invalid);
        }
    }

    @Override
    public void call(Activity a, String op, JSONObject p, Consumer<JSONObject> done) {
        try {
            JobScheduler scheduler = a.getSystemService(JobScheduler.class);
            if ("drain".equals(op)) {
                SharedPreferences prefs = a.getSharedPreferences("surface.jobs", 0);
                JSONArray ids = new JSONArray();
                for (String key : prefs.getAll().keySet()) ids.put(Integer.parseInt(key));
                prefs.edit().clear().apply();
                reply(done, ids, null);
                return;
            }
            int id = p.getInt("id");
            if (id < 1) throw new IllegalArgumentException("Invalid job ID");
            if ("cancel".equals(op)) {
                scheduler.cancel(id);
                reply(done, true, null);
            } else if ("schedule".equals(op)) {
                PersistableBundle extras = new PersistableBundle();
                extras.putString("title", p.optString("title"));
                extras.putString("body", p.optString("body"));
                long delay = Math.multiplyExact(p.getLong("delaySeconds"), 1000L);
                if (delay < 0) throw new IllegalArgumentException("Invalid delay");
                JobInfo job = new JobInfo.Builder(id, new ComponentName(a, DeferredJob.class))
                    .setMinimumLatency(delay).setExtras(extras).build();
                reply(done, scheduler.schedule(job) == JobScheduler.RESULT_SUCCESS, null);
            } else throw new IllegalArgumentException("Unknown operation");
        } catch (Exception error) {
            reply(done, null, error.toString());
        }
    }

}
